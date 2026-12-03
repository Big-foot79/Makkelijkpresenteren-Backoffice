<?php

namespace App\Pricing;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\Bid;
use App\Models\BidLine;
use App\Models\Product;
use App\Models\Task;
use App\Models\WooOrder;
use Illuminate\Support\Collection;

/** Reuse of valid bids: which bid fits an order (same end customer, same product). */
class BidMatcher
{
    /** @return Collection<int, BidLine> valid bid lines for a product, optionally only for one customer */
    public function validLines(Product $product, ?string $customer = null): Collection
    {
        $wanted = $customer !== null ? Bid::normalizeCustomer($customer) : null;

        return BidLine::query()
            ->where('product_id', $product->id)
            ->whereHas('bid', fn ($q) => $q->valid())
            ->with('bid.supplier:id,name')
            ->get()
            ->filter(fn (BidLine $l) => $wanted === null || ($wanted !== '' && self::sameCustomer($wanted, Bid::normalizeCustomer($l->bid->end_customer))))
            ->sortBy('unit_price')
            ->values();
    }

    /** "gemeente zwolle" matches "gemeente zwolle afdeling ict", not "zwolle". Short names must match exactly. */
    private static function sameCustomer(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];

        return mb_strlen($short) >= 8 && str_starts_with($long, $short.' ');
    }

    /** A new webshop order: a task per valid bid that fits, so it is used (and its conditions met). */
    public function forOrder(WooOrder $order): int
    {
        if (blank($order->company)) {
            return 0;
        }

        $tasks = 0;

        foreach ($order->lines ?? [] as $line) {
            $product = Product::query()->where('woo_id', $line['woo_product_id'] ?? 0)->first();

            foreach ($product ? $this->validLines($product, $order->company) : [] as $bidLine) {
                $bid = $bidLine->bid;
                $quantity = (int) ($line['quantity'] ?? 0);
                $exists = Task::query()->where('subject_type', $bid->getMorphClass())->where('subject_id', $bid->id)
                    ->where('data->order', $order->number)->exists();

                if ($exists) {
                    continue;
                }

                Task::create([
                    'kind' => TaskKind::Other,
                    'status' => TaskStatus::Open,
                    'title' => "Geldige bid voor order {$order->number}: {$bid->end_customer}",
                    'description' => collect([
                        "{$product->name}: bid ".($bid->number ?: '(zonder nummer)').' bij '.($bid->supplier?->name ?? 'onbekende leverancier')
                            .' voor € '.number_format((float) $bidLine->unit_price, 2, ',', '.').' per stuk, geldig tot '.($bid->valid_until?->format('d-m-Y') ?? 'onbepaald').'.',
                        $quantity < $bidLine->min_quantity ? "Let op: de order heeft {$quantity} stuks, de bid geldt vanaf {$bidLine->min_quantity}." : null,
                        $bid->single_delivery ? 'Voorwaarde: in één keer afnemen, geen deelleveringen.' : null,
                        'Bestel bij '.($bid->supplier?->name ?? 'de leverancier').' met dit quotenummer.',
                    ])->filter()->implode("\n"),
                    'data' => ['order' => $order->number, 'bid_line_id' => $bidLine->id],
                    'subject_type' => $bid->getMorphClass(),
                    'subject_id' => $bid->id,
                ]);
                $tasks++;
            }
        }

        return $tasks;
    }
}
