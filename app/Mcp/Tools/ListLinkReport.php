<?php

namespace App\Mcp\Tools;

use App\Models\WooProduct;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('The link report (Webshop → Koppelrapport): WooCommerce products and how they link to the backoffice on EAN. Without `status` the counts per status; with `status` (e.g. no_ean, ean_suggested) the products: Woo id, SKU, name, brand, EAN, suggested EAN and where it came from. Use search-supplier-items with the SKU or name to look for a missing EAN.')]
class ListLinkReport extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(WooProduct::MATCH_STATUSES))],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $counts = WooProduct::query()->selectRaw('match_status, count(*) as n')->groupBy('match_status')->pluck('n', 'match_status');

        if (blank($validated['status'] ?? null) && blank($validated['search'] ?? null)) {
            return Response::structured(['total' => $counts->sum(), 'by_status' => $counts->all()]);
        }

        $products = WooProduct::query()
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('match_status', $v))
            ->when($validated['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('name', 'like', "%{$v}%")->orWhere('sku', 'like', "%{$v}%")->orWhere('ean', $v)))
            ->orderBy('brand')->orderBy('name')
            ->limit($validated['limit'] ?? 50)
            ->get();

        return Response::structured([
            'count' => $products->count(),
            'products' => $products->map(fn (WooProduct $p) => [
                'woo_id' => $p->woo_id,
                'status' => $p->match_status,
                'type' => $p->type,
                'shop_status' => $p->status,
                'sku' => $p->sku,
                'name' => $p->name,
                'brand' => $p->brand,
                'ean' => $p->ean,
                'suggested_ean' => $p->suggested_ean,
                'suggested_from' => $p->suggested_from,
                'supplier_matches' => $p->supplier_matches,
                'linked_product_id' => $p->product_id,
            ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_keys(WooProduct::MATCH_STATUSES))->description('Only products with this link status.'),
            'search' => $schema->string()->description('Words in the name or SKU, or an EAN.'),
            'limit' => $schema->integer()->min(1)->max(200)->description('Maximum number, default 50.'),
        ];
    }
}
