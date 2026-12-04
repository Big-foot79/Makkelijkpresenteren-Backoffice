<?php

namespace App\Mcp\Tools;

use App\Models\PriceList;
use App\Models\PriceListItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Price and range lists of manufacturers and distributors: brand, validity, status, columns and number of rows. With `id`, also the lines (optionally only those whose model, EAN, group or note contains `search`, e.g. "EOL").')]
class ListPriceLists extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'id' => ['nullable', 'integer'],
            'brand' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $lists = PriceList::query()
            ->when($validated['id'] ?? null, fn ($q, $v) => $q->whereKey($v))
            ->when($validated['brand'] ?? null, fn ($q, $v) => $q->where('brand', 'like', "%{$v}%"))
            ->latest()
            ->limit(25)
            ->get();

        return Response::structured([
            'lists' => $lists->map(fn (PriceList $l) => [
                'id' => $l->id,
                'name' => $l->name,
                'brand' => $l->brand,
                'range_list' => (bool) $l->is_range,
                'valid_from' => $l->valid_from?->toDateString(),
                'valid_until' => $l->valid_until?->toDateString(),
                'status' => $l->status,
                'rows' => $l->rows_imported,
                'columns' => $l->columns,
                'from_mail' => $l->inbound_mail_id,
                'lines' => isset($validated['id']) ? $l->items()
                    ->when($validated['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('mpn', 'like', "%{$v}%")->orWhere('ean', $v)->orWhere('category', 'like', "%{$v}%")->orWhere('note', 'like', "%{$v}%")->orWhere('description', 'like', "%{$v}%")))
                    ->limit($validated['limit'] ?? 100)->get()
                    ->map(fn (PriceListItem $i) => $i->only(['ean', 'mpn', 'description', 'category', 'note', 'purchase_price', 'msrp']))->all() : null,
            ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('One list, with its lines.'),
            'brand' => $schema->string()->description('Only lists of this brand.'),
            'search' => $schema->string()->description('With id: only lines matching this (model, EAN, group, note).'),
            'limit' => $schema->integer()->min(1)->max(500)->description('With id: maximum number of lines, default 100.'),
        ];
    }
}
