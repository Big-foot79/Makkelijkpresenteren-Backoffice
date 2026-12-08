<?php

namespace App\Pricing;

use App\Jobs\CheckMargins;
use App\Models\JobRun;
use App\Models\PriceList;
use App\Support\Brands;
use App\Support\Parse;
use App\Support\Spreadsheet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Reads an uploaded price list with the column mapping chosen on screen. */
class PriceListImporter
{
    /** Header words that point to a field; the first match wins. */
    private const GUESSES = [
        'ean' => ['ean', 'gtin', 'barcode', 'upc'],
        'mpn' => ['=product', 'model suffix', 'mpn', 'mfpn', 'mfr part', 'manufacturer part', 'fabrikantnummer', 'part number', 'partnumber', 'part no', 'artikelnummer', 'artikelnr', 'art.nr', 'model', 'product code', 'productcode', 'sku', 'type'],
        'brand' => ['merk', 'brand', 'fabrikant', 'manufacturer', 'vendor'],
        'description' => ['=description', 'omschrijving', 'description', 'productnaam', 'product name', 'naam', 'name'],
        // Sony: "List Price T2" is the EU list price (T1 is for non-EU countries).
        'msrp' => ['list price t2', 'adviesprijs', 'advies', 'msrp', 'rrp', 'srp', 'catalogus', 'list price', 'listprice', 'retail', 'consumentenprijs', 'bruto', 'end user'],
        // "Managed Acount" (LG, sic) is the purchase price of a managed account.
        'purchase_price' => ['managed ac', 'bid', 'netto', 'net price', 'nettoprijs', 'inkoop', 'dealer', 'special', 'project', 'reseller', 'price', 'prijs'],
        'note' => ['news', 'remark', 'opmerking', 'notes', 'status', 'eol'],
    ];

    /** @return list<string> */
    public static function headers(PriceList $list): array
    {
        return self::mergedHeaders(self::path($list), $list->sheet, $list->header_row);
    }

    /**
     * The header names of a row, completed with the row above when that one also looks like a header (at
     * least two filled cells, and not just a title). LG puts "Managed Acount / excl. VAT" above "MSRP".
     *
     * @return list<string>
     */
    public static function mergedHeaders(string $path, int $sheet, int $row): array
    {
        $above = [];
        $cells = [];

        foreach (Spreadsheet::rows($path, $sheet) as $number => $values) {
            if ($number === $row - 1) {
                $above = $values;
            } elseif ($number === $row) {
                $cells = $values;
                break;
            }
        }

        // Hidden columns are left out: what the sender hides is not what the list is about.
        $hidden = array_flip(Spreadsheet::hiddenColumns($path, $sheet));
        $visible = fn (array $row) => array_map(fn ($v, $i) => isset($hidden[$i]) ? '' : $v, $row, array_keys($row));
        $cells = $visible($cells);
        $above = $visible($above);

        if (count(array_filter($above, fn ($v) => trim($v) !== '')) < 2) {
            return $cells;
        }

        $merged = [];
        foreach (range(0, max(count($cells), count($above)) - 1) as $i) {
            $top = trim($above[$i] ?? '');
            $own = trim($cells[$i] ?? '');
            $merged[] = $own === '' ? $top : ($top === '' || mb_strtolower($top) === mb_strtolower($own) ? $own : $top.' '.$own);
        }

        return $merged;
    }

    /**
     * Find the header row: of the first rows, the one whose names match the most fields.
     * Price lists by mail often start with a title, a date or a confidentiality line.
     */
    public static function detectHeaderRow(PriceList $list): int
    {
        return self::detectHeaderRowIn(self::path($list), $list->sheet);
    }

    public static function detectHeaderRowIn(string $path, int $sheet): int
    {
        $best = [1, 0];
        $previous = [];

        foreach (Spreadsheet::rows($path, $sheet) as $number => $cells) {
            $score = count(self::guess($cells));

            // A header over two rows scores with the row above it.
            if (count(array_filter($previous, fn ($v) => trim($v) !== '')) >= 2) {
                $score = max($score, count(self::guess(array_map(fn ($own, $top) => trim((string) $own) !== '' ? $own : (string) $top, array_pad($cells, count($previous), ''), array_pad($previous, count($cells), '')))));
            }

            if ($score > $best[1]) {
                $best = [$number, $score];
            }

            if ($number >= 25) {
                break;
            }

            $previous = $cells;
        }

        return $best[0];
    }

    /**
     * Guess field => column index from the header names.
     *
     * @param  list<string>  $headers
     * @return array<string, int>
     */
    public static function guess(array $headers): array
    {
        $lower = array_map(fn ($h) => mb_strtolower(trim($h)), $headers);
        $taken = [];
        $columns = [];

        foreach (self::GUESSES as $field => $words) {
            foreach ($words as $word) {
                foreach ($lower as $index => $header) {
                    $hit = str_starts_with($word, '=') ? $header === substr($word, 1) : str_contains($header, $word);
                    if ($header !== '' && ! isset($taken[$index]) && $hit) {
                        $columns[$field] = $index;
                        $taken[$index] = true;

                        continue 3;
                    }
                }
            }
        }

        return $columns;
    }

    public function import(PriceList $list, JobRun $run): string
    {
        $columns = array_filter($list->columns ?? [], fn ($c) => $c !== null && $c !== '');

        if (! isset($columns['ean']) && ! isset($columns['mpn'])) {
            throw new RuntimeException('Kies een kolom voor EAN of artikelnummer fabrikant.');
        }

        if (! isset($columns['msrp']) && ! isset($columns['purchase_price'])) {
            throw new RuntimeException('Kies een kolom voor adviesprijs of inkoop-/bidprijs.');
        }

        $path = self::path($list);
        $sheets = [$list->sheet => [$list->header_row, $columns]];

        // Every other sheet with an EAN column and a price, with its own header row (LG: Signage and Hotel TV).
        if ($list->all_sheets) {
            foreach (array_keys(Spreadsheet::sheets($path)) as $index) {
                if ($index === $list->sheet) {
                    continue;
                }

                $header = self::detectHeaderRowIn($path, $index);
                $guess = self::guess(self::mergedHeaders($path, $index, $header));

                if (isset($guess['ean']) && (isset($guess['msrp']) || isset($guess['purchase_price']))) {
                    $sheets[$index] = [$header, $guess];
                } else {
                    $run->info('Tabblad '.(Spreadsheet::sheets($path)[$index] ?? $index + 1).' overgeslagen: geen EAN- of prijskolom');
                }
            }
        }

        $rows = [];
        $skipped = 0;

        $sheetNames = Spreadsheet::sheets($path);

        foreach ($sheets as $sheet => [$headerRow, $sheetColumns]) {
            $headerEan = isset($sheetColumns['ean']) ? mb_strtolower(trim(self::mergedHeaders($path, $sheet, $headerRow)[$sheetColumns['ean']] ?? '')) : null;
            // Until a product group heading comes along, the sheet is the group (when there are several).
            $category = count($sheets) > 1 ? Parse::text($sheetNames[$sheet] ?? null, 150) : null;
            $headerCells = self::mergedHeaders($path, $sheet, $headerRow);
            $hidden = array_flip(Spreadsheet::hiddenColumns($path, $sheet));
            // A group heading on its own row since the last product: a repeated header after it changes nothing.
            $heading = false;

            foreach (Spreadsheet::rows($path, $sheet) as $number => $cells) {
                if ($number <= $headerRow) {
                    continue;
                }

                // Hidden columns hold technical keys (Sony: "RowKey", "BraviaB2B|Default|||"), not data.
                foreach ($hidden as $i => $_) {
                    if (isset($cells[$i])) {
                        $cells[$i] = '';
                    }
                }

                $get = fn (string $field) => isset($sheetColumns[$field]) ? ($cells[(int) $sheetColumns[$field]] ?? null) : null;

                // A product group with the header repeated ("Commercial Lite- 4K Display ... EAN Code").
                $eanCell = mb_strtolower(trim((string) $get('ean')));
                if ($eanCell !== '' && $headerEan && str_contains($headerEan, $eanCell)) {
                    if ($heading) {
                        continue;
                    }

                    // The group name is the cell that is not a column name; a plain repeated header (Sony puts the
                    // group on its own row above it) keeps the group already found.
                    $names = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $headerCells);
                    $category = Parse::text(collect($cells)->first(fn ($c) => trim($c) !== '' && mb_strtolower(trim($c)) !== $eanCell && ! in_array(mb_strtolower(trim($c)), $names, true)), 150) ?? $category;

                    continue;
                }

                // A product group heading on its own row ("AcousticCoverage™ Ceiling Series").
                $filled = array_values(array_filter($cells, fn ($c) => trim((string) $c) !== ''));
                if (count($filled) === 1 && blank($get('mpn')) && blank($get('ean')) && blank($get('msrp')) && blank($get('purchase_price'))) {
                    $category = Parse::text($filled[0], 150);
                    $heading = true;

                    continue;
                }

                // A column without a header in front of the data that holds a remark ("EOL with stock" before the model).
                $loose = collect($cells)->filter(fn ($c, $i) => $i < min($sheetColumns) && trim((string) $c) !== '' && trim($headerCells[$i] ?? '') === '')->implode(' ');

                $row = [
                    'ean' => Parse::ean($get('ean')),
                    'mpn' => Parse::text($get('mpn'), 100),
                    'brand' => Brands::canonical(Parse::text($get('brand'), 100)),
                    'description' => Parse::description($get('description'), 255),
                    'category' => $category,
                    'note' => Parse::text(trim(($get('note') ?? '').' '.$loose) ?: null, 255),
                    'msrp' => Parse::decimal($get('msrp')),
                    'purchase_price' => Parse::decimal($get('purchase_price')),
                ];

                if (($row['ean'] === null && $row['mpn'] === null) || ($row['msrp'] === null && $row['purchase_price'] === null)) {
                    $skipped++;

                    continue;
                }

                $row['description'] ??= Parse::description(trim(($category ? $category.' – ' : '').$row['mpn']), 255);
                $row['ean_source'] = $row['ean'] ? 'list' : null;
                $rows[] = $row;
                $heading = false;
            }
        }

        if ($rows === []) {
            throw new RuntimeException("Geen bruikbare regels gevonden ({$skipped} overgeslagen). Klopt de kopregel en de kolomkeuze?");
        }

        $run->info(count($rows).' regels ingelezen uit '.count($sheets)." tabblad(en), {$skipped} overgeslagen (geen nummer of prijs)");

        return $this->store($list, $rows, $run);
    }

    /**
     * Save the lines of a list (from a file or from a mail): find EANs by part number, replace the old lines,
     * and let an older range list of the same manufacturer lapse.
     *
     * @param  list<array{ean: ?string, mpn: ?string, description: ?string, msrp: ?float, purchase_price: ?float}>  $rows
     */
    public function store(PriceList $list, array $rows, JobRun $run): string
    {
        $rows = array_map(fn ($r) => $r + ['brand' => null, 'category' => null, 'note' => null, 'ean_source' => ($r['ean'] ?? null) ? 'list' : null], $rows);
        $rows = $this->resolveEansByMpn($rows, $list->brand);

        // A "buy price" that is just the list price (no discount filled in, as in Sony's list with an empty
        // accreditation) is no purchase price: counting it would make every product look like a bad deal.
        $both = array_filter($rows, fn ($r) => ($r['purchase_price'] ?? null) !== null && ($r['msrp'] ?? null) !== null);
        $same = array_filter($both, fn ($r) => abs((float) $r['purchase_price'] - (float) $r['msrp']) < 0.01);
        if (count($both) >= 5 && count($same) >= 0.9 * count($both)) {
            $rows = array_map(fn ($r) => array_merge($r, ['purchase_price' => null]), $rows);
            $run->warning('De inkoopkolom is gelijk aan de lijstprijs (geen korting ingevuld): alleen de lijstprijs is als adviesprijs ingelezen, niet als inkoop.');
        }

        $withoutEan = count(array_filter($rows, fn ($r) => $r['ean'] === null));
        $byMpn = count(array_filter($rows, fn ($r) => $r['ean_source'] === 'mpn'));

        DB::transaction(function () use ($list, $rows, $withoutEan) {
            $list->items()->delete();

            foreach (array_chunk($rows, 1000) as $chunk) {
                $list->items()->insert(array_map(fn ($r) => $r + ['price_list_id' => $list->id], $chunk));
            }

            $list->update([
                'status' => 'imported',
                'rows_imported' => count($rows),
                'rows_without_ean' => $withoutEan,
                'imported_at' => now(),
            ]);
        });

        $run->info("{$byMpn} EAN's gevonden via artikelnummer of model (bij de leveranciers of in de webshop)");

        if ($withoutEan) {
            $run->warning("{$withoutEan} regels zonder EAN: voor de shop tellen die pas mee als een leverancier het artikelnummer met EAN voert; in Odoo worden ze herkend op modelnummer (Odoo-rapport, Nu ophalen)");
        }

        // A newer list of the same manufacturer replaces the older one: its prices no longer count.
        if ($list->is_range && $list->brand) {
            $older = PriceList::query()->whereKeyNot($list->id)->where('is_range', true)->where('brand', $list->brand)
                ->where('status', 'imported')
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', today()))
                ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $list->valid_from ?? today()))
                ->get();

            foreach ($older as $old) {
                $old->update(['valid_until' => ($list->valid_from ?? today())->copy()->subDay()]);
                $run->info("Oudere lijst {$old->name} geldt niet meer (vervangen door deze)");
            }
        }

        // New prices: check the margins again (after this run, on the queue).
        CheckMargins::dispatch();

        return sprintf('%d regels ingelezen, waarvan %d zonder EAN', count($rows), $withoutEan);
    }

    /**
     * Rows without EAN: look them up when exactly one EAN fits. Keys tried per row: the part number,
     * and the model in the description ("Yealink MVC860-C5-000" -> "MVC860-C5-000"; Midwich puts
     * an order number in the part number column and the model in the name). Looked up at the
     * suppliers (manufacturer part number) and in the webshop (product SKU).
     */
    private function resolveEansByMpn(array $rows, ?string $brand): array
    {
        $keysPerRow = [];
        $rowBrands = [];

        foreach ($rows as $i => $row) {
            if ($row['ean'] !== null) {
                continue;
            }

            $keys = array_filter([$row['mpn'], self::modelFromDescription($row['description'], $row['brand'] ?? $brand)]);
            $keysPerRow[$i] = array_values(array_unique(array_map(fn ($k) => mb_strtolower(trim($k)), $keys)));
            $rowBrands[$i] = mb_strtolower((string) ($row['brand'] ?? $brand));
        }

        $allKeys = array_values(array_unique(array_merge([], ...array_values($keysPerRow))));
        $found = [];

        foreach (array_chunk($allKeys, 500) as $chunk) {
            DB::table('supplier_items')
                ->whereNotNull('ean')
                ->where('is_listed', true)
                ->whereIn(DB::raw('lower(mpn)'), $chunk)
                ->get(['mpn as k', 'ean', 'brand'])
                ->concat(DB::table('products')->whereNotNull('ean')->whereIn(DB::raw('lower(sku)'), $chunk)->get(['sku as k', 'ean', 'brand']))
                ->each(function ($hit) use (&$found) {
                    $found[mb_strtolower($hit->k)][$hit->ean] = mb_strtolower((string) $hit->brand);
                });
        }

        foreach ($keysPerRow as $i => $keys) {
            $eans = [];

            $rowBrand = (string) Brands::canonical($rowBrands[$i] ?? '');

            foreach ($keys as $key) {
                // Short keys ("100", "A1") match too easily.
                if (mb_strlen($key) < 4) {
                    continue;
                }

                // A known brand on both sides must agree.
                foreach ($found[$key] ?? [] as $ean => $hitBrand) {
                    if ($rowBrand === '' || $hitBrand === '' || mb_strtolower((string) Brands::canonical($hitBrand)) === mb_strtolower($rowBrand)) {
                        $eans[$ean] = true;
                    }
                }
            }

            if (count($eans) === 1) {
                $rows[$i]['ean'] = (string) array_key_first($eans);
                $rows[$i]['ean_source'] = 'mpn';
            }
        }

        return $rows;
    }

    /** The model in a description like "Yealink MVC860-C5-000": everything after the brand (or the first word). */
    private static function modelFromDescription(?string $description, ?string $brand): ?string
    {
        $description = trim((string) $description);

        $model = $brand && stripos($description, $brand.' ') === 0
            ? substr($description, strlen($brand) + 1)
            : (str_contains($description, ' ') ? substr($description, strpos($description, ' ') + 1) : null);

        return $model !== null && preg_match('/\d/', $model) ? trim($model) : null;
    }

    public static function path(PriceList $list): string
    {
        return Storage::disk('local')->path($list->file_path);
    }
}
