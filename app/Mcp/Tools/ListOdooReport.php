<?php

namespace App\Mcp\Tools;

use App\Models\OdooTemplate;
use App\Models\OdooVariant;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('The Odoo products (Pro-Vision) as the backoffice reads them each night, and the Odoo report. Without arguments: counts per finding and per creator. With `finding` or `search`: the products with their variants (barcode, cost and sales price, linked backoffice product), who created them and a proposed name in the house style "Merk - Serie/Type - extra -".')]
class ListOdooReport extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $v = $request->validate([
            'finding' => ['nullable', Rule::in(array_keys(OdooTemplate::FINDINGS))],
            'search' => ['nullable', 'string', 'max:100'],
            'created_by' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        if (blank($v['finding'] ?? null) && blank($v['search'] ?? null) && blank($v['created_by'] ?? null)) {
            $templates = OdooTemplate::query()->get(['findings', 'created_by', 'findings_since']);

            return Response::structured([
                'templates' => $templates->count(),
                'variants' => OdooVariant::query()->count(),
                'variants_linked' => OdooVariant::query()->whereNotNull('product_id')->count(),
                'variants_at_a_supplier' => OdooVariant::query()->whereNotNull('suppliers')->count(),
                'variants_cost_differs' => OdooVariant::query()->where('cost_differs', true)->count(),
                'variants_barcode_proposed' => OdooVariant::query()->whereNotNull('proposed_barcode')->count(),
                'to_clean_up' => $templates->whereNotNull('findings_since')->count(),
                'by_finding' => collect(OdooTemplate::FINDINGS)->map(fn ($label, $key) => $templates->filter(fn ($t) => in_array($key, $t->findings ?? [], true))->count())->all(),
                'to_clean_up_by_creator' => $templates->whereNotNull('findings_since')->countBy('created_by')->all(),
                'fetched_at' => OdooTemplate::query()->max('fetched_at'),
            ]);
        }

        $rows = OdooTemplate::query()
            ->with(['variants.product:id,name'])
            ->when($v['finding'] ?? null, fn ($q, $f) => $q->whereJsonContains('findings', $f))
            ->when($v['created_by'] ?? null, fn ($q, $c) => $q->where('created_by', 'like', "%{$c}%"))
            ->when($v['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")
                ->orWhereHas('variants', fn ($x) => $x->where('barcode', $s)->orWhere('name', 'like', "%{$s}%"))))
            ->orderByDesc('odoo_created_at')
            ->limit($v['limit'] ?? 50)
            ->get();

        return Response::structured([
            'count' => $rows->count(),
            'products' => $rows->map(fn (OdooTemplate $t) => [
                'odoo_id' => $t->odoo_id,
                'name' => $t->name,
                'proposed_name' => $t->proposed_name,
                'category' => $t->category,
                'tags' => $t->tags,
                'findings' => $t->findings,
                'created_by' => $t->created_by,
                'created_at' => $t->odoo_created_at?->toIso8601String(),
                'variants' => $t->variants->map(fn (OdooVariant $x) => [
                    'odoo_id' => $x->odoo_id,
                    'name' => $x->name,
                    'barcode' => $x->barcode,
                    'proposed_barcode' => $x->proposed_barcode,
                    'proposed_barcode_from' => $x->proposed_barcode_from,
                    'cost_price' => $x->cost_price,
                    'sales_price' => $x->sales_price,
                    'backoffice_product' => $x->product?->name,
                    'matched_by' => $x->matched_by,
                    'suppliers' => $x->suppliers,
                    'expected_cost' => $x->expected_cost,
                ])->all(),
            ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'finding' => $schema->string()->enum(array_keys(OdooTemplate::FINDINGS))->description('Only products with this finding.'),
            'search' => $schema->string()->description('Words in the name, or a barcode.'),
            'created_by' => $schema->string()->description('Part of the name of who created it in Odoo.'),
            'limit' => $schema->integer()->min(1)->max(200)->description('Maximum number, default 50.'),
        ];
    }
}
