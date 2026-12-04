<?php

namespace App\Suppliers;

use App\Models\Product;
use App\Models\SupplierItem;
use App\Support\Brands;
use Illuminate\Support\Collection;

/**
 * Finds the other EANs under which distributors list a product: same manufacturer part number (the
 * product's SKU) and the same brand. Stored on the product as supplier_eans; availability, purchase price and
 * the lifecycle check look at all of a product's EANs.
 */
class SupplierEanMatcher
{
    /** @param  Collection<int, Product>|null  $products  Returns how many products got other EANs. */
    public function refresh(?Collection $products = null): int
    {
        $products ??= Product::query()->whereNotNull('sku')->whereNotNull('brand')->get();
        $products = $products->filter(fn (Product $p) => filled($p->sku) && filled($p->brand));

        if ($products->isEmpty()) {
            return 0;
        }

        $norm = fn (?string $v) => strtoupper(preg_replace('/\s+/', '', (string) $v));
        $skus = $products->pluck('sku')->flatMap(fn ($s) => [$s, strtoupper($s), strtolower($s)])->unique()->values();

        $items = SupplierItem::query()->where('is_listed', true)->whereNotNull('ean')->whereIn('mpn', $skus)
            ->get(['mpn', 'ean', 'brand'])
            ->groupBy(fn ($i) => $norm($i->mpn));

        $changed = 0;

        foreach ($products as $product) {
            $brand = mb_strtolower((string) Brands::canonical($product->brand));

            $eans = collect($items->get($norm($product->sku), []))
                // The same brand, or a supplier line without brand.
                ->filter(fn ($i) => blank($i->brand) || mb_strtolower((string) Brands::canonical($i->brand)) === $brand)
                ->pluck('ean')
                ->reject(fn ($e) => $e === $product->ean)
                ->unique()->sort()->values()->all();

            $eans = $eans === [] ? null : $eans;

            if ($product->supplier_eans !== $eans) {
                $product->forceFill(['supplier_eans' => $eans])->saveQuietly();
                $changed++;
            }
        }

        return $changed;
    }
}
