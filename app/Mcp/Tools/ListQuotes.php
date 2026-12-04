<?php

namespace App\Mcp\Tools;

use App\Models\Quote;
use App\Models\QuoteLine;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Quotes to business customers: company, status, validity, lines with shop price and quote price (excl. VAT), and the discount as a shop coupon. Contact details are left out.')]
class ListQuotes extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(Quote::STATUSES))],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $quotes = Quote::query()->with('lines.product')
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->latest()
            ->limit($validated['limit'] ?? 25)
            ->get();

        return Response::structured([
            'quotes' => $quotes->map(fn (Quote $q) => [
                'id' => $q->id,
                'number' => $q->number,
                'company' => $q->company,
                'status' => $q->status,
                'valid_until' => $q->valid_until->toDateString(),
                'order' => $q->woo_order_number,
                'shop_total' => $q->shopTotal(),
                'quote_total' => $q->quoteTotal(),
                'discount' => $q->discount(),
                'lines' => $q->lines->map(fn (QuoteLine $l) => [
                    'product' => $l->product?->name, 'quantity' => $l->quantity, 'shop_price' => $l->shopPrice(), 'quote_price' => (float) $l->quote_price,
                ])->all(),
            ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_keys(Quote::STATUSES))->description('Only quotes with this status.'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum number, default 25.'),
        ];
    }
}
