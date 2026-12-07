<?php

namespace App\Odoo;

use App\Models\OdooVariant;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\SupplierItem;
use App\Support\Brands;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Odoo variants without barcode, recognised on brand + model number at a distributor (or in a brand's
 * price list with EANs): the EAN they should get. Only proposals; "Barcodes zetten" writes them.
 * Safe by design: only one EAN for that model, never an EAN that is already on another Odoo product,
 * and not when the prices are far apart (probably another product).
 */
class OdooBarcodeProposals
{
    public function run(): int
    {
        $inOdoo = OdooVariant::query()->whereNotNull('barcode')->pluck('barcode')->flip();
        $indexes = [];
        $proposed = 0;

        OdooVariant::query()->whereNull('barcode')->with('template:odoo_id,name')->each(function (OdooVariant $v) use ($inOdoo, &$indexes, &$proposed) {
            $brand = self::brandOf($v->template?->name ?? $v->name);
            $match = $brand ? $this->find($v, $brand, $indexes) : null;

            if ($match && isset($inOdoo[$match['ean']])) {
                $match = null; // already on another Odoo product: that is for the duplicate report, not a proposal
            }

            $v->forceFill([
                'proposed_barcode' => $match['ean'] ?? null,
                'proposed_barcode_from' => $match['from'] ?? null,
            ])->saveQuietly();
            $proposed += $match ? 1 : 0;
        });

        // Variants that got a barcode in the meantime lose their proposal.
        OdooVariant::query()->whereNotNull('barcode')->whereNotNull('proposed_barcode')->update(['proposed_barcode' => null, 'proposed_barcode_from' => null]);

        return $proposed;
    }

    /** "Audac - BASSO118 -" → AUDAC; "QSC - AD-S Series -" → Q-SYS. */
    public static function brandOf(string $templateName): ?string
    {
        $first = trim(preg_split('/\s+-\s+|\s/', trim($templateName))[0] ?? '');

        foreach (ModelMatcher::ALIASES as $brand => $aliases) {
            if (collect($aliases)->contains(fn ($a) => ModelMatcher::normalise($a) === ModelMatcher::normalise($first))) {
                return $brand;
            }
        }

        return $first !== '' ? Brands::canonical($first) : null;
    }

    /** @return array{ean: string, from: string}|null */
    private function find(OdooVariant $v, string $brand, array &$indexes): ?array
    {
        $index = $indexes[$brand] ??= self::index($brand);

        if ($index->isEmpty()) {
            return null;
        }

        foreach (ModelMatcher::keys($v->template?->name ?? $v->name, $v->name, $brand) as $key) {
            $hit = $index->get($key);

            // No colour in Odoo, while the model exists in exactly one colour.
            if (! $hit) {
                $coloured = collect(['BK', 'WH', 'B', 'W'])->map(fn ($c) => $index->get($key.$c))->filter()->unique('ean');
                $hit = $coloured->count() === 1 ? $coloured->first() : null;
            }

            if (! $hit || $hit['ambiguous']) {
                continue;
            }

            if ((float) $v->sales_price > 0 && $hit['msrp'] > 0 && abs((float) $v->sales_price - $hit['msrp']) > $hit['msrp'] * ModelMatcher::PRICE_TOLERANCE) {
                return null;
            }

            return ['ean' => $hit['ean'], 'from' => "{$hit['source']}: {$hit['mpn']}"];
        }

        return null;
    }

    /** @return Collection<string, array{ean: string, mpn: string, msrp: float, source: string, ambiguous: bool}> normalised model → EAN */
    private static function index(string $brand): Collection
    {
        $names = collect(ModelMatcher::ALIASES[$brand] ?? [$brand])->map(fn ($b) => mb_strtolower($b))->all();

        $rows = SupplierItem::query()->join('suppliers', 'suppliers.id', '=', 'supplier_items.supplier_id')
            ->whereIn(DB::raw('lower(supplier_items.brand)'), $names)
            ->where('supplier_items.is_listed', true)->whereNotNull('supplier_items.ean')->whereNotNull('supplier_items.mpn')
            ->get(['supplier_items.ean', 'supplier_items.mpn', 'supplier_items.msrp', 'suppliers.name as source'])
            ->concat(PriceListItem::query()->join('price_lists', 'price_lists.id', '=', 'price_list_items.price_list_id')
                ->whereIn(DB::raw('lower(price_lists.brand)'), $names)
                ->whereNotNull('price_list_items.ean')->whereNotNull('price_list_items.mpn')
                ->get(['price_list_items.ean', 'price_list_items.mpn', 'price_list_items.msrp', 'price_lists.name as source']));

        // Distributors sometimes use different EANs for one model: then the shop's EAN wins, if it is one of them.
        $shopEans = Product::query()->whereIn('ean', $rows->pluck('ean')->unique())->pluck('ean')->flip();

        return $rows->groupBy(fn ($r) => ModelMatcher::normalise($r->mpn))
            ->map(function (Collection $group) use ($shopEans) {
                $eans = $group->pluck('ean')->unique();
                $shop = $eans->filter(fn ($e) => isset($shopEans[$e]));
                $first = $eans->count() > 1 && $shop->count() === 1 ? $group->firstWhere('ean', $shop->first()) : $group->first();

                return [
                    'ean' => $first->ean,
                    'mpn' => $first->mpn,
                    'msrp' => (float) $group->max('msrp'),
                    'source' => $first->source,
                    // Two different EANs for one model: not sure which, so no proposal.
                    'ambiguous' => $eans->count() > 1 && $shop->count() !== 1,
                ];
            });
    }
}
