<?php

namespace App\Inbox;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\InboundMail;
use App\Models\JobRun;
use App\Models\PriceList;
use App\Models\Task;
use App\Pricing\PriceListImporter;
use App\Shop\Lifecycle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Phase 5f. A price table in the text of a mail (iiyama sends these: "Wijzigingen n.a.v. nieuwe prijslijst",
 * price increases). In the text every cell is a line and empty cells disappear, so a row is recognised by its
 * model number and the values after it:
 *
 *   TW3226AS-B3P / 4948570125708 / € 699 / € 578 / [€ 577] / [opmerking] / € 491
 *   model          EAN             street incl. / street excl. = advice / [our price] / [note] / expected purchase
 *
 * Models the manufacturer advises to take offline ("… aanraad offline te halen") get the note "EOL", so they
 * show under "EOL volgens de fabrikant". Such a mail lists part of the range, not all of it.
 */
class PriceMailReader
{
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mrt' => 3, 'maa' => 3, 'apr' => 4, 'mei' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /** A model number: capitals and digits, at least one of each ("LH5041UHS-B2AG", "WP D002C", "MD-CART02-S1"). */
    private static function isModel(string $token): bool
    {
        return (bool) preg_match('/^[A-Z0-9][A-Z0-9\-\. ]{3,24}$/', $token)
            && preg_match('/[A-Z]/', $token) && preg_match('/\d/', $token)
            && ! preg_match('/^EAN\b/', $token) && ! preg_match('/^\d+$/', $token);
    }

    private static function price(string $token): ?float
    {
        if (! str_contains($token, '€')) {
            return null;
        }

        $value = preg_replace('/[^\d,.]/', '', $token);
        // Dutch: 1.049 or 1.049,00 or 288,43
        $value = str_replace('.', '', $value);

        return $value === '' ? null : (float) str_replace(',', '.', $value);
    }

    /**
     * @return array{rows: list<array{mpn: string, ean: ?string, msrp: ?float, purchase_price: ?float, note: ?string}>, offline: list<string>, has_purchase: bool, valid_from: ?string}
     */
    public static function parse(string $text, ?Carbon $received = null): array
    {
        $received ??= now();
        $text = preg_split('/^\s*(Met vriendelijke groet|Kind regards)/mi', $text)[0];
        $tokens = array_values(array_filter(array_map(fn ($l) => trim(str_replace("\u{00A0}", ' ', $l)), preg_split('/\R/u', $text)), fn ($l) => $l !== ''));

        // The models to take offline: model tokens right after the sentence that says so.
        $offline = [];
        foreach ($tokens as $i => $token) {
            if (preg_match('/offline/i', $token)) {
                for ($j = $i + 1; $j < count($tokens) && self::isModel($tokens[$j]); $j++) {
                    $offline[] = $tokens[$j];
                }
                // The models may follow after one more sentence ("Deze zijn inmiddels op…").
                if ($offline === []) {
                    for ($j = $i + 2; $j < count($tokens) && self::isModel($tokens[$j]); $j++) {
                        $offline[] = $tokens[$j];
                    }
                }
            }
        }

        // The table: a row starts at a model token and runs to the next one; only rows with a price count.
        $headerText = mb_strtolower(implode(' ', array_filter($tokens, fn ($t) => ! self::isModel($t) && self::price($t) === null && mb_strlen($t) < 40)));
        $hasPurchase = str_contains($headerText, 'inkoop');
        $rows = [];
        $current = null;

        $close = function () use (&$current, &$rows, $hasPurchase) {
            if ($current && count($current['prices']) >= 2) {
                $prices = $current['prices'];
                $rows[] = [
                    'mpn' => $current['mpn'],
                    'ean' => $current['ean'],
                    'description' => null,
                    'msrp' => $prices[1],                                                   // street price excl. VAT
                    'purchase_price' => $hasPurchase && count($prices) >= 3 ? end($prices) : null,
                    'note' => $current['notes'] ? Str::limit(implode(' · ', $current['notes']), 250, '') : null,
                ];
            }
            $current = null;
        };

        foreach ($tokens as $token) {
            if (self::isModel($token) && ! in_array($token, $offline, true)) {
                $close();
                $current = ['mpn' => $token, 'ean' => null, 'prices' => [], 'notes' => []];

                continue;
            }

            if (! $current) {
                continue;
            }

            if (preg_match('/^(?:EAN\s*)?(\d{13})$/', $token, $m)) {
                $current['ean'] = $m[1];
            } elseif (($price = self::price($token)) !== null) {
                $current['prices'][] = $price;
            } elseif (preg_match('/^[→↑↓]$/u', $token)) {
                $current['notes'][] = ['→' => 'prijs gelijk', '↑' => 'prijsverhoging', '↓' => 'prijsverlaging'][$token];
            } elseif (preg_match('/[a-z]/', $token) && mb_strlen($token) <= 120) {
                $current['notes'][] = $token;
            }
        }
        $close();

        foreach ($offline as $model) {
            $rows[] = ['mpn' => $model, 'ean' => null, 'description' => null, 'msrp' => null, 'purchase_price' => null, 'note' => 'EOL: advies fabrikant om offline te halen'];
        }

        return ['rows' => $rows, 'offline' => $offline, 'has_purchase' => $hasPurchase, 'valid_from' => self::date($tokens, $received)];
    }

    /** "ingaande op 2 november 2026", or a lone "16-feb" (the last such date up to the day received). */
    private static function date(array $tokens, Carbon $received): ?string
    {
        $text = implode(' ', $tokens);
        $months = 'januari|februari|maart|april|mei|juni|juli|augustus|september|oktober|november|december';

        if (preg_match('/(\d{1,2})\s+('.$months.')\s+(\d{4})/i', $text, $m)) {
            return Carbon::create((int) $m[3], self::MONTHS[mb_substr(mb_strtolower($m[2]), 0, 3)], (int) $m[1])->toDateString();
        }

        // "(2 november)" without a year: the nearest such date around the day received.
        if (preg_match('/(\d{1,2})\s+('.$months.')\b/i', $text, $m)) {
            $date = Carbon::create($received->year, self::MONTHS[mb_substr(mb_strtolower($m[2]), 0, 3)], (int) $m[1]);

            return ($date->gt($received->copy()->addMonths(2)) ? $date->subYear() : $date)->toDateString();
        }

        foreach ($tokens as $token) {
            if (preg_match('/^(\d{1,2})-([a-z]{3})$/i', $token, $m) && isset(self::MONTHS[mb_strtolower($m[2])])) {
                $date = Carbon::create($received->year, self::MONTHS[mb_strtolower($m[2])], (int) $m[1]);

                return ($date->gt($received) ? $date->subYear() : $date)->toDateString();
            }
        }

        return null;
    }

    /** At least a few model rows with prices: a price mail. */
    public static function looksLikePriceMail(string $text): bool
    {
        return count(self::parse($text)['rows']) >= 3;
    }

    public function read(InboundMail $mail): ?PriceList
    {
        // The subject often has the date ("… ingaande op 2 november 2026").
        $parsed = self::parse($mail->subject."\n".$mail->body_text, $mail->received_at);
        $brand = RangeMailImporter::brand($mail->subject.' '.$mail->from_name.' '.$mail->from_address.' '.$mail->body_text);

        if (! $brand || count($parsed['rows']) < 3) {
            $mail->update(['note' => $brand ? 'Geen prijstabel met modellen gevonden in de tekst.' : 'Merk niet herkend in de mail.']);

            return null;
        }

        if ($list = PriceList::query()->where('inbound_mail_id', $mail->id)->first()) {
            return $list;   // already read
        }

        // The mail text is the source file of this list.
        $path = 'price-lists/'.Str::uuid().'.txt';
        Storage::disk('local')->put($path, (string) $mail->body_text);

        $list = PriceList::create([
            'name' => $brand.' – '.Str::limit((string) $mail->subject, 120, ''),
            'brand' => $brand,
            'file_path' => $path,
            'file_name' => 'mailtekst.txt',
            'is_range' => false,   // part of the range, not all of it
            'valid_from' => $parsed['valid_from'] ?? $mail->received_at->toDateString(),
            'inbound_mail_id' => $mail->id,
            'columns' => ['mpn' => 0, 'ean' => 1, 'msrp' => 3, 'purchase_price' => $parsed['has_purchase'] ? 6 : null],
            'header_row' => 1,
        ]);

        JobRun::track('pricelist.mail', "Prijsinformatie {$brand} uit de mail", fn (JobRun $run) => app(PriceListImporter::class)->store($list, $parsed['rows'], $run), $list);

        self::task($list->fresh());

        $mail->update([
            'kind' => 'price_list',
            'status' => 'processed',
            'processed_at' => now(),
            'note' => sprintf('Prijslijst %s: %d modellen%s%s', $list->name, count($parsed['rows']) - count($parsed['offline']),
                $parsed['has_purchase'] ? ', met verwachte inkoop' : '', $parsed['offline'] ? ', '.count($parsed['offline']).' offline te halen' : ''),
        ]);

        return $list;
    }

    /** One task with what a list from the mailbox means for the shop. */
    public static function task(PriceList $list): void
    {
        $diff = app(Lifecycle::class)->compareRange($list);
        $parts = array_filter([
            $list->is_range ? $diff['missing']->count().' niet meer op de lijst' : null,
            $diff['eol']->count().' EOL',
            $diff['new']->count().' nieuw',
        ]);

        Task::create([
            'kind' => TaskKind::Approval,
            'status' => TaskStatus::Open,
            'title' => ($list->is_range ? 'Nieuwe assortimentslijst ' : 'Nieuwe prijsinformatie ').$list->brand.': '.implode(', ', $parts),
            'description' => "{$list->name} kwam binnen per mail en is ingelezen. Per merk tellen de prijzen van de nieuwste lijst met dat product.\n"
                .'Op de prijslijst staan de knoppen '.($list->is_range ? '"Niet meer op de lijst", ' : '').'"EOL volgens de fabrikant" en "Nieuw op de lijst".',
            'subject_type' => $list->getMorphClass(),
            'subject_id' => $list->id,
        ]);
    }
}
