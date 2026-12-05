<?php

namespace App\Pricing;

use App\Models\BrandTerm;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a product really costs us, per EAN. Three candidates, the lowest wins:
 *  - bid:      a purchase/bid price from a current uploaded price list;
 *  - discount: the advice price minus the brand's usual discount (Merkafspraken);
 *  - list:     the lowest distributor price-list price.
 * The advice price comes from a current uploaded price list, or else from a distributor (TD Synnex).
 */
class PurchasePrice
{
    /** Results per EAN within one request or job (the service is scoped). */
    private array $memo = [];

    private ?Collection $terms = null;

    /** Forget cached results, e.g. after a price list was read in. */
    public function flush(): void
    {
        $this->memo = [];
        $this->terms = null;
    }

    /**
     * @param  list<string>  $eans
     * @return Collection<string, array{expected: ?float, source: ?string, label: ?string, supplier: ?string, list: ?array, bid: ?array, discount: ?array}>
     */
    public function forEans(array $eans): Collection
    {
        $eans = array_values(array_unique(array_filter($eans)));
        $missing = array_values(array_diff($eans, array_keys($this->memo)));

        if ($missing !== []) {
            $this->memo = $this->calculate($missing)->all() + $this->memo;
        }

        return collect($eans)->mapWithKeys(fn (string $ean) => [$ean => $this->memo[$ean]]);
    }

    private function calculate(array $eans): Collection
    {

        $supplierItems = DB::table('supplier_items as i')
            ->join('suppliers as s', 's.id', '=', 'i.supplier_id')
            ->whereIn('i.ean', $eans)
            ->where('i.is_listed', true)
            ->get(['i.ean', 'i.sku', 'i.net_price', 'i.msrp', 'i.brand', 's.name as supplier', 's.id as supplier_id'])
            ->groupBy('ean');

        $listItems = DB::table('price_list_items as pi')
            ->join('price_lists as pl', 'pl.id', '=', 'pi.price_list_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'pl.supplier_id')
            ->whereIn('pi.ean', $eans)
            ->where('pl.status', 'imported')
            ->where(fn ($q) => $q->whereNull('pl.valid_from')->orWhere('pl.valid_from', '<=', now()->toDateString()))
            ->where(fn ($q) => $q->whereNull('pl.valid_until')->orWhere('pl.valid_until', '>=', now()->toDateString()))
            ->orderByDesc('pl.valid_from')
            ->orderByDesc('pl.imported_at')
            ->get(['pi.ean', 'pi.msrp', 'pi.purchase_price', 'pl.id as list_id', 'pl.name as list_name', 'pl.brand', 's.name as supplier'])
            ->groupBy('ean')
            // Per brand only the newest list that has the product counts: a price increase replaces the old
            // price, also when the new list is partial (iiyama mails only list what changed).
            ->map(fn ($rows) => $rows->unique(fn ($r) => $r->brand ? 'brand:'.mb_strtolower($r->brand) : 'list:'.$r->list_id)->values());

        $productBrands = Product::query()->whereIn('ean', $eans)->pluck('brand', 'ean');

        $terms = $this->terms ??= BrandTerm::query()->with('supplier:id,name')->get()->keyBy(fn (BrandTerm $t) => mb_strtolower($t->brand));

        return collect($eans)->mapWithKeys(function (string $ean) use ($supplierItems, $listItems, $productBrands, $terms) {
            $items = collect($supplierItems->get($ean, []));
            $lists = collect($listItems->get($ean, []));

            $cheapest = $items->whereNotNull('net_price')->sortBy(fn ($i) => (float) $i->net_price)->first();
            $list = $cheapest ? ['price' => (float) $cheapest->net_price, 'supplier' => $cheapest->supplier, 'sku' => $cheapest->sku] : null;
            $distributorPrices = $items->whereNotNull('net_price')->sortBy(fn ($i) => (float) $i->net_price)
                ->map(fn ($i) => ['price' => (float) $i->net_price, 'supplier' => $i->supplier, 'sku' => $i->sku])->values()->all();

            $bidRow = $lists->whereNotNull('purchase_price')->sortBy(fn ($i) => (float) $i->purchase_price)->first();
            $bid = $bidRow ? ['price' => (float) $bidRow->purchase_price, 'price_list' => $bidRow->list_name, 'price_list_id' => $bidRow->list_id, 'price_list_brand' => $bidRow->brand, 'supplier' => $bidRow->supplier] : null;

            // The lowest price from a brand's own list (manufacturer or bid), for checks that only trust agreements.
            $agreedRow = $lists->whereNotNull('purchase_price')->filter(fn ($i) => filled($i->brand))->sortBy(fn ($i) => (float) $i->purchase_price)->first();
            $agreedList = $agreedRow ? ['price' => (float) $agreedRow->purchase_price, 'price_list' => $agreedRow->list_name] : null;

            $brand = $productBrands->get($ean)
                ?? $lists->pluck('brand')->filter()->first()
                ?? $items->pluck('brand')->filter()->first();
            $term = $brand ? $terms->get(mb_strtolower(trim($brand))) : null;

            $msrpFromList = $lists->whereNotNull('msrp')->first();
            $msrp = $msrpFromList
                ? ['price' => (float) $msrpFromList->msrp, 'from' => $msrpFromList->list_name]
                : (($row = $items->whereNotNull('msrp')->sortByDesc(fn ($i) => (float) $i->msrp)->first()) ? ['price' => (float) $row->msrp, 'from' => $row->supplier] : null);

            $discount = $term && $msrp && (float) $term->discount_percent > 0 ? [
                'price' => round($msrp['price'] * (1 - (float) $term->discount_percent / 100), 2),
                'msrp' => $msrp['price'],
                'msrp_from' => $msrp['from'],
                'percent' => (float) $term->discount_percent,
                'brand' => $term->brand,
                'supplier' => $term->supplier?->name,
            ] : null;

            $candidates = array_filter([
                'bid' => $bid ? $bid['price'] : null,
                'discount' => $discount ? $discount['price'] : null,
                'list' => $list ? $list['price'] : null,
            ], fn ($p) => $p !== null);

            asort($candidates);
            $source = array_key_first($candidates);

            return [$ean => [
                'expected' => $source ? $candidates[$source] : null,
                'source' => $source,
                'label' => match ($source) {
                    'bid' => 'Prijslijst '.$bid['price_list'],
                    'discount' => sprintf('Adviesprijs € %s − %s%% (%s)%s', number_format($discount['msrp'], 2, ',', '.'), rtrim(rtrim(number_format($discount['percent'], 2, ',', ''), '0'), ','), $discount['brand'], $discount['supplier'] ? ' via '.$discount['supplier'] : ''),
                    'list' => 'Distributeur '.$list['supplier'],
                    default => null,
                },
                'supplier' => match ($source) {
                    'bid' => $bid['supplier'],
                    'discount' => $discount['supplier'],
                    'list' => $list['supplier'],
                    default => null,
                },
                'list' => $list,
                'lists' => $distributorPrices,
                'bid' => $bid,
                'agreed_list' => $agreedList,
                'discount' => $discount,
                // The advice price (manufacturer list first, else the highest a distributor gives).
                'msrp' => $msrp,
            ]];
        });
    }

    /** Over all EANs of a product (its own and the supplier EANs): the lowest expected purchase counts. */
    public function forProduct(?Product $product): ?array
    {
        if (! $product || $product->matchEans() === []) {
            return null;
        }

        $results = $this->forEans($product->matchEans())->filter();

        return $results->sortBy(fn ($r) => [$r['expected'] === null ? 1 : 0, (float) $r['expected']])->first();
    }

    public function forEan(?string $ean): ?array
    {
        return $ean ? $this->forEans([$ean])->get($ean) : null;
    }

    /** Margin as a share of the selling price (excl. VAT), in percent. */
    public static function marginPercent(?float $sellingPrice, ?float $purchase): ?float
    {
        return $sellingPrice > 0 && $purchase !== null ? round(($sellingPrice - $purchase) / $sellingPrice * 100, 1) : null;
    }
}
