<?php

namespace App\Pricing;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Task;
use Illuminate\Support\Collection;

/**
 * Which shop products sell below the minimum margin. Only agreed purchase prices count: a bid or
 * purchase price from a brand's own price list (a distributor's list such as Midwich does not count), or the advice price minus the brand's discount (Merkafspraken).
 * Distributor list prices are left out on purpose: with bids they are rarely what we really pay.
 * Nothing changes in the shop; the result is one task and the tab "Marge te laag" under Producten.
 */
class MarginCheck
{
    public function __construct(private readonly PurchasePrice $prices) {}

    public static function minimum(): float
    {
        return (float) Setting::read('quote.min_margin', '10');
    }

    public function run(JobRun $run): string
    {
        $this->prices->flush();
        $min = self::minimum();
        $stats = ['checked' => 0, 'low' => 0, 'new' => 0, 'distributor_only' => 0];

        Product::query()->whereNotNull('woo_id')->whereNull('lifecycle')->whereNotNull('ean')
            ->chunkById(500, function (Collection $products) use ($min, $run, &$stats) {
                $this->prices->forEans($products->flatMap(fn (Product $p) => $p->matchEans())->all());

                foreach ($products as $product) {
                    $stats['checked']++;
                    $check = $this->evaluate($product, $min);

                    if ($check['source'] === 'distributor') {
                        $stats['distributor_only']++;
                    }

                    $low = $check['low'];

                    if ($low) {
                        $stats['low']++;

                        if (! $product->margin_low_since) {
                            $stats['new']++;
                            $run->info(sprintf('%s: marge %s%% (verkoop € %s, afgesproken inkoop € %s)', $product->sku ?: $product->name,
                                number_format($check['margin'], 1, ',', ''), number_format($check['selling'], 2, ',', '.'), number_format($check['agreed'], 2, ',', '.')));
                        }
                    }

                    $product->forceFill([
                        'margin_check' => $check + ['accepted_purchase' => $product->margin_check['accepted_purchase'] ?? null],
                        'margin_low_since' => $low ? ($product->margin_low_since ?? now()) : null,
                    ])->saveQuietly();
                }
            });

        $this->summaryTask($min, $stats['distributor_only']);

        return sprintf('%d producten gecontroleerd: %d onder %s%% marge (%d nieuw); %d alleen met distributeursprijs, niet beoordeeld',
            $stats['checked'], $stats['low'], self::format($min), $stats['new'], $stats['distributor_only']);
    }

    /**
     * @return array{source: string, agreed: ?float, agreed_label: ?string, msrp: ?float, selling: ?float, margin: ?float, low: bool, checked_at: string}
     */
    public function evaluate(Product $product, ?float $min = null): array
    {
        $min ??= self::minimum();
        $selling = (float) ($product->sale_price > 0 ? $product->sale_price : $product->webshop_price) ?: null;

        $best = null;
        $hasDistributor = false;

        foreach ($this->prices->forEans($product->matchEans())->filter() as $result) {
            // A price list counts as an agreement only when it is a brand's own list (manufacturer, bid);
            // a distributor's list (no brand, e.g. Midwich) is just a distributor price.
            $hasDistributor = $hasDistributor || (isset($result['bid']['price']) && blank($result['bid']['price_list_brand'] ?? null));

            foreach (['agreed_list' => 'Prijslijst '.($result['agreed_list']['price_list'] ?? ''), 'discount' => 'Adviesprijs − '.self::format($result['discount']['percent'] ?? 0).'% ('.($result['discount']['brand'] ?? '').')'] as $key => $label) {
                if (isset($result[$key]['price']) && ($best === null || $result[$key]['price'] < $best['price'])) {
                    $best = ['price' => (float) $result[$key]['price'], 'label' => $label, 'msrp' => $result['discount']['msrp'] ?? null];
                }
            }

            $hasDistributor = $hasDistributor || isset($result['list']['price']);
        }

        $margin = $best ? PurchasePrice::marginPercent($selling, $best['price']) : null;
        $accepted = $product->margin_check['accepted_purchase'] ?? null;

        return [
            'source' => $best ? 'agreed' : ($hasDistributor ? 'distributor' : 'none'),
            'agreed' => $best['price'] ?? null,
            'agreed_label' => $best['label'] ?? null,
            'msrp' => $best['msrp'] ?? null,
            'selling' => $selling,
            'margin' => $margin,
            // Accepted earlier at this purchase price: only report again when the purchase price changes.
            'low' => $margin !== null && $margin < $min && ($accepted === null || abs((float) $accepted - $best['price']) > 0.009),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /** Accept the low margin at the current agreed purchase price. */
    public static function accept(Product $product): void
    {
        $check = $product->margin_check ?? [];
        $product->forceFill([
            'margin_check' => ['accepted_purchase' => $check['agreed'] ?? null, 'low' => false] + $check,
            'margin_low_since' => null,
        ])->save();
    }

    /** Set the regular shop price to the advice price. Returns false when no advice price is known. */
    public static function toAdvicePrice(Product $product): bool
    {
        $msrp = $product->margin_check['msrp'] ?? null;

        if (! $msrp) {
            return false;
        }

        $product->update(['webshop_price' => round((float) $msrp, 2)]);
        $product->forceFill(['margin_low_since' => null])->saveQuietly();

        return true;
    }

    public function summaryTask(?float $min = null, int $distributorOnly = 0): void
    {
        $min ??= self::minimum();
        $low = Product::query()->whereNotNull('margin_low_since')->whereNull('lifecycle')->count();
        $task = Task::query()->active()->where('kind', TaskKind::PriceDeviation)->where('data->type', 'margin')->first();

        if ($low === 0) {
            $task?->resolve(TaskStatus::Done, 'Geen producten meer onder de minimummarge');

            return;
        }

        ($task ?? new Task(['kind' => TaskKind::PriceDeviation, 'status' => TaskStatus::Open]))->fill([
            'title' => "{$low} producten onder ".self::format($min).'% marge',
            'description' => 'Gerekend met de afgesproken inkoop (bid, prijslijst of adviesprijs min merkkorting), niet met distributeursprijzen. '
                .'Zie Webshop → Producten, tabblad "Marge te laag". Per product: Prijs naar adviesprijs, zelf de prijs aanpassen, of Lage marge accepteren.'
                .($distributorOnly ? " {$distributorOnly} producten hebben alleen een distributeursprijs en zijn niet beoordeeld." : ''),
            'data' => ['type' => 'margin', 'low' => $low, 'min_margin' => $min],
        ])->save();
    }

    public static function format(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, ',', ''), '0'), ',');
    }
}
