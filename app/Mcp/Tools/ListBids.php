<?php

namespace App\Mcp\Tools;

use App\Models\Bid;
use App\Models\BidLine;
use App\Models\BidRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Project bids (special purchase prices per end customer, e.g. iiyama via ALSO or TD Synnex) with their lines, kick-back and status; plus the open bid requests to manufacturers. Prices excl. VAT.')]
class ListBids extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(Bid::STATUSES))],
            'customer' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $bids = Bid::query()->with(['supplier:id,name', 'lines.product:id,name,sku'])
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($validated['customer'] ?? null, fn ($q, $v) => $q->where('end_customer', 'like', "%{$v}%"))
            ->latest()
            ->limit($validated['limit'] ?? 25)
            ->get();

        return Response::structured([
            'bids' => $bids->map(fn (Bid $b) => [
                'id' => $b->id,
                'number' => $b->number,
                'end_customer' => $b->end_customer,
                'supplier' => $b->supplier?->name,
                'brand' => $b->brand,
                'valid_until' => $b->valid_until?->toDateString(),
                'status' => $b->status,
                'order' => $b->woo_order_number,
                'single_delivery' => $b->single_delivery,
                'lines' => $b->lines->map(fn (BidLine $l) => [
                    'product' => $l->product?->name ?? $l->description,
                    'mpn' => $l->mpn ?? $l->product?->sku,
                    'ean' => $l->ean,
                    'min_quantity' => $l->min_quantity,
                    'bid_price' => (float) $l->unit_price,
                    'distributor_price' => $l->distributor_price !== null ? (float) $l->distributor_price : null,
                    'ordered' => $l->quantity_ordered,
                    'kick_back_total' => $l->kickBackTotal(),
                    'claimed' => $l->claimed_at?->toDateString(),
                ])->all(),
            ])->all(),
            'open_requests' => BidRequest::query()->whereIn('status', ['draft', 'sent'])->with('supplier:id,name')->latest()->limit(25)->get()
                ->map(fn (BidRequest $r) => [
                    'id' => $r->id, 'order' => $r->order_number, 'brand' => $r->brand, 'end_customer' => $r->end_customer,
                    'via' => $r->supplier?->name, 'status' => $r->status, 'sent_at' => $r->sent_at?->toIso8601String(),
                    'lines' => collect($r->lines)->map(fn ($l) => "{$l['quantity']} × {$l['name']}")->all(),
                ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_keys(Bid::STATUSES))->description('Only bids with this status.'),
            'customer' => $schema->string()->description('Part of the end customer name.'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum number of bids, default 25.'),
        ];
    }
}
