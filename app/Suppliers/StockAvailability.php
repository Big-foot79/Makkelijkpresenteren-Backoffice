<?php

namespace App\Suppliers;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stock per EAN across suppliers, following the decisions of 28 Oct 2026:
 * - never sum across suppliers (several channels can share one distribution centre);
 * - the highest quantity at a single supplier decides the status;
 * - a supplier's stock list older than max_age_days does not count;
 * - more than ample_above = "ruim", 1..ample_above = "beperkt", 0 = "op nalevering"
 *   (with the earliest expected date, where a supplier delivers one);
 * - no stock anywhere, but carried by a distributor that gives no stock data (a current price list
 *   with "assume available", e.g. Midwich) = "leverbaar" (decision 28 Nov 2026).
 */
class StockAvailability
{
    /** Suppliers whose stock is only a monthly snapshot (Audiobizz): shown, but never on the site. */
    public const NOT_ON_SITE = ['audiobizz'];

    public const STATUS_LABELS = [
        'ample' => 'Ruim op voorraad',
        'limited' => 'Beperkt op voorraad',
        'available' => 'Leverbaar',
        'backorder' => 'Op nalevering',
        'unknown' => 'Onbekend',
    ];

    private const RANK = ['ample' => 4, 'limited' => 3, 'available' => 2, 'backorder' => 1, 'unknown' => 0];

    /**
     * Availability per product over all its EANs (its own and the supplier EANs): the best one counts.
     *
     * @param  iterable<Product>  $products
     * @return Collection<int, array> keyed by product id
     */
    public function forProducts(iterable $products): Collection
    {
        $products = collect($products);
        $all = $this->forEans($products->flatMap(fn ($p) => $p->matchEans())->all());

        return $products->mapWithKeys(function ($p) use ($all) {
            $results = collect($p->matchEans())->map(fn ($e) => $all->get($e))->filter();

            if ($results->isEmpty()) {
                return [$p->id => null];
            }

            $best = $results->sortByDesc(fn ($r) => [self::RANK[$r['status']] ?? 0, $r['best_quantity'] ?? 0])->first();

            // Every supplier line of every EAN, so the product screen shows where the stock is.
            return [$p->id => ['suppliers' => $results->flatMap(fn ($r) => $r['suppliers'])->values()->all()] + $best];
        });
    }

    public function forProduct($product): ?array
    {
        return $this->forProducts([$product])->get($product->id);
    }

    /**
     * @param  list<string>  $eans  normalised EANs
     * @return Collection<string, array{status: string, label: string, best_quantity: int, best_supplier: ?string, next_date: ?string, suppliers: list<array>}>
     */
    public function forEans(array $eans): Collection
    {
        $eans = array_values(array_unique(array_filter($eans)));

        if ($eans === []) {
            return collect();
        }

        $maxAge = (int) config('backoffice.stock.max_age_days');

        $lines = DB::table('supplier_items as i')
            ->join('suppliers as s', 's.id', '=', 'i.supplier_id')
            ->leftJoin('supplier_stock as st', function ($join) {
                $join->on('st.supplier_id', '=', 'i.supplier_id')
                    ->on('st.sku', '=', 'i.sku')
                    ->on('st.job_run_id', '=', 's.current_stock_run_id');
            })
            ->whereIn('i.ean', $eans)
            ->where('i.is_listed', true)
            ->groupBy('i.ean', 's.id', 's.name', 's.code', 's.stock_as_of', 'i.sku')
            ->select([
                'i.ean', 'i.sku', 's.name as supplier', 's.code as supplier_code', 's.stock_as_of',
                DB::raw(config('backoffice.stock.locations') === 'sum'
                    ? 'coalesce(sum(st.quantity), 0) as quantity'
                    : 'coalesce(max(st.quantity), 0) as quantity'),
                DB::raw('min(st.next_date) as next_date'),
                DB::raw('count(st.id) as stock_lines'),
            ])
            ->get();

        // Distributors without stock data whose current price list says: assume available.
        $assumed = DB::table('price_list_items as pi')
            ->join('price_lists as pl', 'pl.id', '=', 'pi.price_list_id')
            ->whereIn('pi.ean', $eans)
            ->where('pl.assume_available', true)
            ->where('pl.status', 'imported')
            ->whereNotNull('pi.purchase_price')
            ->where(fn ($q) => $q->whereNull('pl.valid_from')->orWhere('pl.valid_from', '<=', now()->toDateString()))
            ->where(fn ($q) => $q->whereNull('pl.valid_until')->orWhere('pl.valid_until', '>=', now()->toDateString()))
            ->pluck('pl.name', 'pi.ean');

        return collect($eans)->mapWithKeys(function (string $ean) use ($lines, $maxAge, $assumed) {
            $suppliers = $lines->where('ean', $ean)->map(function ($line) use ($maxAge) {
                $asOf = $line->stock_as_of ? CarbonImmutable::parse($line->stock_as_of) : null;
                $fresh = $asOf !== null && $asOf->gte(now()->subDays($maxAge));

                return [
                    'supplier' => $line->supplier,
                    'supplier_code' => $line->supplier_code,
                    'sku' => $line->sku,
                    'quantity' => (int) $line->quantity,
                    'next_date' => $line->next_date ? substr($line->next_date, 0, 10) : null,
                    'stock_as_of' => $asOf?->toIso8601String(),
                    'counts' => $fresh && $line->stock_lines > 0 && ! in_array($line->supplier_code, self::NOT_ON_SITE, true),
                    // Why a supplier does not count: monthly snapshot, no stock list yet, list too old, or item not in it.
                    'reason' => match (true) {
                        in_array($line->supplier_code, self::NOT_ON_SITE, true) => 'snapshot',
                        $asOf === null => 'no_list',
                        ! $fresh => 'stale',
                        $line->stock_lines == 0 => 'not_in_list',
                        default => null,
                    },
                ];
            })->values();

            $counting = $suppliers->where('counts', true);
            $best = $counting->sortByDesc('quantity')->first();
            $bestQty = (int) ($best['quantity'] ?? 0);
            $ample = (int) config('backoffice.stock.ample_above');

            $status = match (true) {
                $bestQty > $ample => 'ample',
                $bestQty > 0 => 'limited',
                $assumed->has($ean) => 'available',
                $counting->isEmpty() => 'unknown',
                default => 'backorder',
            };

            return [$ean => [
                'status' => $status,
                'label' => self::STATUS_LABELS[$status],
                'best_quantity' => $bestQty,
                'best_supplier' => $bestQty > 0 ? $best['supplier'] : ($status === 'available' ? $assumed->get($ean) : null),
                // A supplier date that has already passed says nothing; leave it out.
                'next_date' => $status === 'backorder'
                    ? $counting->pluck('next_date')->filter(fn ($d) => $d >= now()->toDateString())->sort()->first()
                    : null,
                'suppliers' => $suppliers->all(),
            ]];
        });
    }
}
