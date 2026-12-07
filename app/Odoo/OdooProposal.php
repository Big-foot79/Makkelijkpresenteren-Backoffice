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

    /** $variant: the Odoo variant to update, when chosen in the Odoo report (a product can be in Odoo twice). */
    public function forProduct(Product $product, ?User $user = null, ?OdooVariant $variant = null): OdooExport
    {
        $item = $product->ean ? SupplierItem::query()->where('ean', $product->ean)->whereNotNull('mpn')->orderByDesc('is_listed')->first() : null;

        return $this->make([
            'product_id' => $product->id,
            'ean' => $product->ean,
            'brand' => Brands::canonical($product->brand ?? $item?->brand),
            'model' => $item?->mpn ?? $product->sku,
        ], $this->prices->forProduct($product), $user, $variant);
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

    private function make(array $base, ?array $purchase, ?User $user, ?OdooVariant $pinned = null): OdooExport
    {
        // One open proposal per Odoo variant (when chosen), else per EAN: choosing again refreshes it.
        $export = match (true) {
            $pinned !== null => OdooExport::query()->where('odoo_variant_id', $pinned->odoo_id)->whereIn('status', ['draft', 'ready', 'failed'])->first(),
            filled($base['ean']) => OdooExport::query()->where('ean', $base['ean'])->whereNull('odoo_variant_id')->whereIn('status', ['draft', 'ready', 'failed'])->first(),
            default => null,
        };
        $export ??= new OdooExport(['status' => 'draft', 'created_by' => $user?->id]);

        $cost = isset($purchase['expected']) ? round((float) $purchase['expected'], 2) : null;
        $msrp = isset($purchase['msrp']['price']) ? round((float) $purchase['msrp']['price'], 2) : null;
        // The variant in Odoo: the chosen one, else the one linked to this product (also via a distributor's EAN), else by barcode.
        $existing = $pinned
            ?? (isset($base['product_id']) ? OdooVariant::query()->where('product_id', $base['product_id'])->orderBy('odoo_id')->first() : null)
            ?? ($base['ean'] ? OdooVariant::query()->where('barcode', $base['ean'])->first() : null);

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

        if (! $existing && ($maybe = $export->possiblyInOdoo())->isNotEmpty() && ! $export->confirmed_new) {
            $export->message = 'Mogelijk al in Odoo (zonder barcode): '.$maybe->pluck('name')->implode(' / ').'. Kies bij Controleren het bestaande product, of zet "Toch als nieuw product" aan.';
        }

        // In Odoo more than once (e.g. in a series and as a loose product): only write when a variant was chosen.
        $duplicates = $export->odooDuplicates();
        if (! $pinned && $duplicates->count() > 1) {
            $export->status = 'draft';
            $export->message = 'Staat '.$duplicates->count().' keer in Odoo ('.$duplicates->pluck('name')->implode(' / ').'). Ruim de dubbele op, of kies Prijzen bijwerken bij het juiste product in het Odoo-rapport.';
        }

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
