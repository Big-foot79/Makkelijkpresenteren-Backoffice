<?php

namespace App\Inbox;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\Bid;
use App\Models\BidRequest;
use App\Models\InboundMail;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Task;
use Illuminate\Support\Carbon;

/**
 * Phase 5b. Reads a "Sales Quote" from the mail text (ALSO and TD Synnex send the same layout) into a bid,
 * and links it to the open bid request of that customer and product.
 *
 *   Sales Quote QT80343776 ALSO Nederland B.V.
 *   End-User / Passe / Deurne
 *   No. / Description / Quantity / Unit Price Excl. VAT / Valid until
 *   LH6575UHS-B2AG / 1 / 843,76 / 16-12-2026
 *   Currency / EUR
 */
class BidMailReader
{
    private const DATE = '/^\d{1,2}-\d{1,2}-\d{4}$/';

    /** @return array{number: string, supplier: ?string, end_customer: ?string, city: ?string, lines: list<array>, single_delivery: bool, conditions: ?string}|null */
    public static function parse(string $text): ?array
    {
        // One value per line; the mail text has empty lines between the cells.
        $tokens = array_values(array_filter(array_map(fn ($l) => trim(str_replace("\u{00A0}", ' ', $l)), preg_split('/\R/u', $text)), fn ($l) => $l !== ''));

        $head = null;
        foreach ($tokens as $i => $token) {
            if (preg_match('/^Sales Quote\s+(QT\d+)\s*(.*)$/i', $token, $m)) {
                $head = ['index' => $i, 'number' => strtoupper($m[1]), 'supplier' => trim($m[2]) ?: null];
                break;
            }
        }

        if (! $head) {
            return null;
        }

        $after = fn (string $label, int $from = 0) => collect($tokens)->slice($from)->search(fn ($t) => strcasecmp($t, $label) === 0);

        // End user: the line(s) after "End-User", up to the next label.
        $endCustomer = $city = null;
        if (($e = $after('End-User', $head['index'])) !== false) {
            $endCustomer = $tokens[$e + 1] ?? null;
            $next = $tokens[$e + 2] ?? null;
            $city = $next && ! preg_match('/^(Sales Quote|QT\d+|No\.?)$/i', $next) ? $next : null;
        }

        // Rows: from the "Valid until" header up to "Currency"; a row ends with its date.
        $lines = [];
        $start = $after('Valid until', $head['index']);
        $end = $start !== false ? $after('Currency', $start) : false;

        if ($start !== false) {
            $row = [];
            foreach (array_slice($tokens, $start + 1, $end !== false ? $end - $start - 1 : null) as $cell) {
                $row[] = $cell;

                if (preg_match(self::DATE, $cell)) {
                    if (count($row) >= 4) {
                        [$qty, $price] = [$row[count($row) - 3], $row[count($row) - 2]];
                        $lines[] = [
                            'mpn' => $row[0],
                            'description' => count($row) > 4 ? implode(' ', array_slice($row, 1, -3)) : null,
                            'min_quantity' => (int) preg_replace('/\D/', '', $qty),
                            'unit_price' => self::amount($price),
                            'valid_until' => Carbon::createFromFormat('d-m-Y', $cell)->toDateString(),
                        ];
                    }
                    $row = [];
                }
            }
        }

        // Conditions: the sentences after the table about delivery, quantities and kick-back.
        $conditions = collect($tokens)->slice($end !== false ? $end : $head['index'])
            ->takeUntil(fn ($t) => preg_match('/^(Met vriendelijke groet|Kind regards)/i', $t))
            ->filter(fn ($t) => preg_match('/(afname|deellever|kick-?back|minim|aantallen)/i', $t))
            ->unique()->implode("\n");

        return [
            'number' => $head['number'],
            'supplier' => $head['supplier'],
            'end_customer' => $endCustomer,
            'city' => $city,
            'lines' => array_values(array_filter($lines, fn ($l) => $l['unit_price'] !== null && $l['min_quantity'] > 0)),
            'single_delivery' => (bool) preg_match('/in één keer|in een keer|deellevering/iu', $conditions),
            'conditions' => $conditions !== '' ? $conditions : null,
        ];
    }

    /** "843,76", "1.843,76" or "1,843.76" to a number. */
    private static function amount(string $value): ?float
    {
        $value = preg_replace('/[^\d,.]/', '', $value);

        if ($value === '') {
            return null;
        }

        $comma = strrpos($value, ',');
        $dot = strrpos($value, '.');
        $decimal = $comma !== false && ($dot === false || $comma > $dot) ? ',' : '.';
        $value = str_replace($decimal === ',' ? '.' : ',', '', $value);

        return (float) str_replace(',', '.', $value);
    }

    private static function supplier(?string $name, InboundMail $mail): ?Supplier
    {
        $haystack = mb_strtolower($name.' '.$mail->from_address.' '.$mail->body_text);
        $code = match (true) {
            str_contains(mb_strtolower((string) $name), 'also') => 'also',
            str_contains(mb_strtolower((string) $name), 'synnex') => 'tdsynnex',
            str_contains($haystack, '@also.com') => 'also',
            str_contains($haystack, 'synnex') => 'tdsynnex',
            default => null,
        };

        return $code ? Supplier::where('code', $code)->first() : null;
    }

    /** Read the mail into a bid; returns the bid, or null with a note on the mail when it is not a sales quote. */
    public function read(InboundMail $mail): ?Bid
    {
        $parsed = self::parse((string) $mail->body_text);

        if (! $parsed || $parsed['lines'] === []) {
            $mail->update(['note' => 'Geen Sales Quote met artikelen gevonden in de tekst. Voer de bid zo nodig met de hand in.']);

            return null;
        }

        $supplier = self::supplier($parsed['supplier'], $mail);

        // The same quote again (re-sent or forwarded twice) updates the bid instead of adding one.
        $bid = Bid::query()->where('number', $parsed['number'])->where('supplier_id', $supplier?->id)->first() ?? new Bid;
        $products = collect($parsed['lines'])->map(fn ($l) => Product::query()->where('sku', $l['mpn'])->first());

        $bid->fill([
            'number' => $parsed['number'],
            'supplier_id' => $supplier?->id,
            'brand' => $bid->brand ?? $products->filter()->first()?->brand,
            'end_customer' => $parsed['end_customer'],
            'valid_until' => collect($parsed['lines'])->max('valid_until'),
            'single_delivery' => $parsed['single_delivery'],
            'conditions' => $parsed['conditions'],
            'note' => $parsed['city'] ? "Plaats eindklant: {$parsed['city']}" : $bid->note,
            'inbound_mail_id' => $mail->id,
            'status' => $bid->exists ? $bid->status : 'active',
        ])->save();

        if ($bid->wasRecentlyCreated) {
            foreach ($parsed['lines'] as $line) {
                $bid->lines()->create(collect($line)->only(['mpn', 'description', 'min_quantity', 'unit_price'])->all());
            }
        }

        $request = $this->linkRequest($bid);

        $mail->update([
            'status' => 'processed',
            'processed_at' => now(),
            'note' => "Bid {$bid->number} ".($bid->wasRecentlyCreated ? 'aangemaakt' : 'bijgewerkt')
                .($request ? ", gekoppeld aan bidaanvraag voor order {$request->order_number}" : ', geen openstaande bidaanvraag gevonden'),
        ]);

        return $bid;
    }

    /** The open request (sent, or still a draft) of this customer with one of these products; its task becomes "order now". */
    private function linkRequest(Bid $bid): ?BidRequest
    {
        $customer = Bid::normalizeCustomer($bid->end_customer);
        $productIds = $bid->lines()->pluck('product_id')->filter()->all();

        $request = BidRequest::query()->whereIn('status', ['sent', 'draft'])->latest('id')->get()
            ->first(fn (BidRequest $r) => Bid::normalizeCustomer($r->end_customer) === $customer
                && array_intersect(array_column($r->lines, 'product_id'), $productIds) !== []);

        if (! $request) {
            return null;
        }

        $request->update(['status' => 'received', 'bid_id' => $bid->id]);
        $bid->update(['woo_order_number' => $bid->woo_order_number ?? $request->order_number]);

        // An unsent draft no longer needs sending.
        Task::query()->where('subject_type', $request->getMorphClass())->where('subject_id', $request->id)
            ->whereIn('status', TaskStatus::active())->get()
            ->each(fn (Task $t) => $t->resolve(TaskStatus::Done, "Bid {$bid->number} ontvangen"));

        Task::create([
            'kind' => TaskKind::Other,
            'status' => TaskStatus::Open,
            'title' => "Bid {$bid->number} ontvangen: order {$request->order_number} bestellen bij ".($bid->supplier?->name ?? 'de leverancier'),
            'description' => $bid->lines->map(fn ($l) => "{$l->min_quantity} × ".($l->product?->name ?? $l->mpn).' à € '.number_format((float) $l->unit_price, 2, ',', '.'))->implode("\n")
                ."\nGeldig tot ".($bid->valid_until?->format('d-m-Y') ?? '—').'. Bestel met quotenummer '.$bid->number.'.'
                .($bid->single_delivery ? "\nIn één keer afnemen, geen deelleveringen." : ''),
            'data' => ['order' => $request->order_number, 'bid_request_id' => $request->id],
            'subject_type' => $bid->getMorphClass(),
            'subject_id' => $bid->id,
        ]);

        return $request;
    }
}
