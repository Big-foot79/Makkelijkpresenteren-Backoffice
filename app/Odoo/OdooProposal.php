<?php

namespace App\Odoo;

use App\Models\OdooExport;
use App\Models\OdooVariant;
use App\Models\Product;
use App\Models\SupplierItem;
use App\Models\User;
use App\Pricing\PurchasePrice;
use App\Support\Brands;

/**
 * "Naar Odoo": a proposal from what the backoffice knows. Cost = expected purchase; sales price =
 * the advice price, or else cost + 30% (x 1.3). Brand and type come from the product or the
 * distributor article; series, extra and category are for a person to check.
 */
class OdooProposal
{
    public const MARKUP = 1.3;

    public function __construct(private readonly PurchasePrice $prices) {}

    public function forProduct(Product $product, ?User $user = null): OdooExport
    {
        $item = $product->ean ? SupplierItem::query()->where('ean', $product->ean)->whereNotNull('mpn')->orderByDesc('is_listed')->first() : null;

        return $this->make([
            'product_id' => $product->id,
            'ean' => $product->ean,
            'brand' => Brands::canonical($product->brand ?? $item?->brand),
            'model' => $item?->mpn ?? $product->sku,
        ], $this->prices->forProduct($product), $user);
    }

    public function forSupplierItem(SupplierItem $item, ?User $user = null): OdooExport
    {
        $product = $item->ean ? Product::query()->where('ean', $item->ean)->first() : null;

        if ($product) {
            return $this->forProduct($product, $user);
        }

        return $this->make([
            'supplier_item_id' => $item->id,
            'ean' => $item->ean,
            'brand' => Brands::canonical($item->brand),
            'model' => $item->mpn ?? $item->sku,
        ], $item->ean ? $this->prices->forEan($item->ean) : ['expected' => (float) $item->net_price, 'label' => 'Distributeur '.$item->supplier?->name, 'msrp' => $item->msrp ? ['price' => (float) $item->msrp] : null], $user);
    }

    /**
     * A product only in Odoo, recognised on model number in a brand's price list (e.g. Q-SYS):
     * cost = list price minus the brand's discount (else unchanged), sales price = list price.
     */
    public function forOdooVariant(OdooVariant $variant, ?User $user = null): OdooExport
    {
        $export = OdooExport::query()->where('odoo_variant_id', $variant->odoo_id)->whereIn('status', ['draft', 'ready', 'failed'])->first()
            ?? new OdooExport(['status' => 'draft', 'created_by' => $user?->id]);

        $export->fill([
            'ean' => null,
            'odoo_variant_id' => $variant->odoo_id,
            'brand' => str_replace('Prijslijst ', '', (string) $variant->suppliers) ?: null,
            'model' => $variant->list_model,
            'cost_price' => $variant->expected_cost ?? $variant->cost_price,
            'cost_source' => $variant->expected_cost !== null ? 'Lijstprijs min merkkorting' : 'Huidige kostprijs in Odoo (geen merkkorting ingesteld)',
            'sales_price' => $variant->advice_price ?? $variant->sales_price,
            'price_source' => $variant->advice_price !== null ? 'Lijstprijs '.$variant->list_model : 'Huidige prijs in Odoo',
            'message' => null,
        ]);
        $export->status = $export->missing() === [] ? 'ready' : 'draft';
        $export->save();

        return $export;
    }

    private function make(array $base, ?array $purchase, ?User $user): OdooExport
    {
        // One open proposal per EAN: choosing "Naar Odoo" again refreshes it.
        $export = $base['ean']
            ? OdooExport::query()->where('ean', $base['ean'])->whereIn('status', ['draft', 'ready', 'failed'])->first()
            : null;
        $export ??= new OdooExport(['status' => 'draft', 'created_by' => $user?->id]);

        $cost = isset($purchase['expected']) ? round((float) $purchase['expected'], 2) : null;
        $msrp = isset($purchase['msrp']['price']) ? round((float) $purchase['msrp']['price'], 2) : null;
        $existing = $base['ean'] ? OdooVariant::query()->where('barcode', $base['ean'])->first() : null;

        [$price, $priceSource] = match (true) {
            $msrp !== null => [$msrp, 'Adviesprijs'],
            // Already in Odoo: keep its sales price, unless that is below cost + 30%.
            $existing?->sales_price !== null && ($cost === null || (float) $existing->sales_price >= round($cost * self::MARKUP, 2)) => [(float) $existing->sales_price, 'Huidige prijs in Odoo'],
            $cost !== null => [round($cost * self::MARKUP, 2), 'Kostprijs + 30%'],
            default => [null, null],
        };

        $export->fill($base + [
            'cost_price' => $cost,
            'cost_source' => $purchase['label'] ?? null,
            'sales_price' => $price,
            'price_source' => $priceSource,
            'odoo_variant_id' => $existing?->odoo_id,
            'message' => null,
        ]);

        // A starting point for the category: where this brand's products mostly are in Odoo.
        if (! $existing && ! $export->odoo_template_id) {
            $export->odoo_category_id ??= self::categoryOfBrand($export->brand);
        }

        $export->status = $export->missing() === [] ? 'ready' : 'draft';
        $export->save();

        return $export;
    }

    /** The category most used in Odoo for this brand's linked products, as a starting point. */
    private static function categoryOfBrand(?string $brand): ?int
    {
        if (! $brand) {
            return null;
        }

        return OdooVariant::query()
            ->join('products', 'products.id', '=', 'odoo_variants.product_id')
            ->join('odoo_templates', 'odoo_templates.odoo_id', '=', 'odoo_variants.odoo_template_id')
            ->where('products.brand', $brand)
            ->whereNotNull('odoo_templates.category_id')
            ->selectRaw('odoo_templates.category_id, count(*) as n')
            ->groupBy('odoo_templates.category_id')
            ->orderByDesc('n')
            ->value('odoo_templates.category_id');
    }
}
