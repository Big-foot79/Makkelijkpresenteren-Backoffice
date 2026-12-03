<?php

namespace App\Pricing;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\BidRequest;
use App\Models\BrandTerm;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\SupplierStock;
use App\Models\Task;
use App\Models\WooOrder;
use App\Support\Brands;
use Illuminate\Support\Collection;

/**
 * Phase 5d. A paid webshop order with products of a brand that works with bids (Merkafspraken: "Bidprijzen
 * per mail") gets a prepared bid request and a task. Nothing is sent until someone approves it.
 */
class BidRequester
{
    /** Order statuses where the order really goes ahead: paid, or "on hold" for payment on account. */
    public const GOING_AHEAD = ['processing', 'on-hold', 'completed'];

    public const STOPPED = ['cancelled', 'refunded', 'failed'];

    public function __construct(private readonly BidMatcher $matcher) {}

    public function forOrder(WooOrder $order): int
    {
        if (in_array($order->status, self::STOPPED, true)) {
            $this->cancel($order);

            return 0;
        }

        if (! in_array($order->status, self::GOING_AHEAD, true)) {
            return 0;
        }

        $terms = BrandTerm::query()->where('bid_source', 'mail')->get()->keyBy(fn (BrandTerm $t) => mb_strtolower((string) Brands::canonical($t->brand)));

        if ($terms->isEmpty()) {
            return 0;
        }

        $created = 0;

        // Order lines with their product, grouped by the product's brand.
        $byBrand = collect($order->lines ?? [])
            ->map(fn ($line) => ['line' => $line, 'product' => Product::query()->where('woo_id', $line['woo_product_id'] ?? 0)->first()])
            ->filter(fn ($l) => $l['product'] && $terms->has(mb_strtolower((string) Brands::canonical($l['product']->brand))))
            ->groupBy(fn ($l) => mb_strtolower((string) Brands::canonical($l['product']->brand)));

        foreach ($byBrand as $brandKey => $lines) {
            $term = $terms[$brandKey];

            if (BidRequest::query()->where('woo_order_id', $order->id)->where('brand', $term->brand)->exists()) {
                continue;
            }

            // A valid bid for this customer and product already covers that line (5c makes a task for it).
            $lines = $lines->reject(fn ($l) => $this->matcher->validLines($l['product'], (string) $order->company)->isNotEmpty())->values();

            if ($lines->isEmpty() || ($term->bid_min_quantity && $lines->sum(fn ($l) => (int) $l['line']['quantity']) < $term->bid_min_quantity)) {
                continue;
            }

            $requestLines = $lines->map(fn ($l) => [
                'product_id' => $l['product']->id,
                'name' => $l['product']->name,
                'mpn' => $l['product']->sku,
                'ean' => $l['product']->ean,
                'quantity' => (int) $l['line']['quantity'],
            ])->all();

            [$supplier, $reason] = $this->preferredSupplier($term, $requestLines);

            $request = BidRequest::create([
                'woo_order_id' => $order->id,
                'order_number' => $order->number,
                'brand' => $term->brand,
                'end_customer' => $order->company,
                'supplier_id' => $supplier?->id,
                'supplier_reason' => $reason,
                'lines' => $requestLines,
                'mail_to' => $term->bid_email,
                'mail_cc' => $term->bid_cc,
                'subject' => $this->subject($order, $requestLines),
                'body' => $this->body($order, $requestLines, $supplier),
            ]);

            Task::create([
                'kind' => TaskKind::Approval,
                'status' => TaskStatus::Open,
                'title' => "Bid aanvragen bij {$term->brand} voor order {$order->number}".($order->company ? ": {$order->company}" : ''),
                'description' => collect($requestLines)->map(fn ($l) => "{$l['quantity']} × {$l['name']}")->implode("\n")
                    ."\nVoorkeursleverancier: ".($supplier?->name ?? 'onbekend')." ({$reason})."
                    .($term->bid_email ? '' : "\nLet op: bij Merkafspraken staat nog geen mailadres voor bidaanvragen van {$term->brand}."),
                'data' => ['bid_request_id' => $request->id, 'order' => $order->number],
                'subject_type' => $request->getMorphClass(),
                'subject_id' => $request->id,
            ]);

            $created++;
        }

        return $created;
    }

    /**
     * The first distributor (in the brand's order of preference) that has every line in stock; otherwise
     * the first one, with the reason.
     *
     * @return array{0: ?Supplier, 1: string}
     */
    public function preferredSupplier(BrandTerm $term, array $lines): array
    {
        $ids = $term->bid_suppliers ?: Supplier::query()->whereIn('code', ['also', 'tdsynnex'])->orderByRaw("code = 'also' desc")->pluck('id')->all();
        $suppliers = Supplier::query()->whereIn('id', $ids)->get()->sortBy(fn (Supplier $s) => array_search($s->id, $ids))->values();

        foreach ($suppliers as $supplier) {
            $short = collect($lines)->filter(fn ($l) => $this->stock($supplier, $l['ean']) < $l['quantity']);

            if ($short->isEmpty()) {
                return [$supplier, 'heeft alles op voorraad'];
            }
        }

        $first = $suppliers->first();

        return [$first, $first ? 'geen leverancier heeft alles op voorraad; eerste keuze' : 'geen leverancier ingesteld'];
    }

    /** Current stock of an EAN at a supplier, from its latest stock list. */
    public function stock(Supplier $supplier, ?string $ean): int
    {
        if (! $ean || ! $supplier->current_stock_run_id) {
            return 0;
        }

        $skus = SupplierItem::query()->where('supplier_id', $supplier->id)->where('ean', $ean)->pluck('sku');

        return (int) SupplierStock::query()->where('job_run_id', $supplier->current_stock_run_id)->whereIn('sku', $skus)->sum('quantity');
    }

    private function subject(WooOrder $order, array $lines): string
    {
        return 'Bidaanvraag '.($order->company ?: 'eindklant').' – '.collect($lines)->map(fn ($l) => "{$l['quantity']}× ".($l['mpn'] ?: $l['name']))->implode(', ');
    }

    private function body(WooOrder $order, array $lines, ?Supplier $supplier): string
    {
        $signature = trim((string) Setting::read('bid.signature', "Met vriendelijke groet,\n\nmakkelijkpresenteren.nl\nPro-Vision AV"));

        return "Goedendag,\n\n"
            ."Graag ontvangen wij een bidprijs voor de volgende eindklant.\n\n"
            .'Eindklant: '.($order->company ?: '…')."\n"
            ."Onze referentie: webshoporder {$order->number}\n\n"
            ."Artikelen:\n"
            .collect($lines)->map(fn ($l) => "- {$l['quantity']} × ".trim(($l['mpn'] ? $l['mpn'].' – ' : '').$l['name']).($l['ean'] ? " (EAN {$l['ean']})" : ''))->implode("\n")."\n\n"
            .($supplier ? "Wij bestellen via {$supplier->name}; graag de bevestiging via {$supplier->name}.\n\n" : '')
            .$signature."\n";
    }

    /** Order stopped: open requests lapse; a request that was already sent becomes a task to withdraw it. */
    private function cancel(WooOrder $order): void
    {
        foreach (BidRequest::query()->where('woo_order_id', $order->id)->whereIn('status', ['draft', 'sent'])->get() as $request) {
            $wasSent = $request->status === 'sent';
            $request->update(['status' => 'cancelled']);

            Task::query()->where('subject_type', $request->getMorphClass())->where('subject_id', $request->id)
                ->whereIn('status', TaskStatus::active())->get()
                ->each(fn (Task $t) => $t->resolve(TaskStatus::Dismissed, "Order {$order->number} is {$order->status}"));

            if ($wasSent) {
                Task::create([
                    'kind' => TaskKind::Other,
                    'status' => TaskStatus::Open,
                    'title' => "Order {$order->number} vervallen: bidaanvraag bij {$request->brand} intrekken",
                    'description' => "De bidaanvraag voor {$request->end_customer} is op {$request->sent_at?->timezone('Europe/Amsterdam')->format('d-m-Y H:i')} verstuurd aan {$request->mail_to}.",
                    'subject_type' => $request->getMorphClass(),
                    'subject_id' => $request->id,
                ]);
            }
        }
    }

    /** @return Collection<int, BidRequest> */
    public static function openFor(WooOrder $order): Collection
    {
        return BidRequest::query()->where('woo_order_id', $order->id)->where('status', 'draft')->get();
    }
}
