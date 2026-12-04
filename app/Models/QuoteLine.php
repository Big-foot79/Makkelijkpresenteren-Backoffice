<?php

namespace App\Models;

use App\Pricing\BidMatcher;
use App\Pricing\PurchasePrice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuoteLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['quote_price' => 'decimal:2'];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** The price the customer would pay in the shop now (sale price if there is one), excl. VAT. */
    public function shopPrice(): float
    {
        return (float) ($this->product?->sale_price ?? $this->product?->webshop_price ?? 0);
    }

    /**
     * What we expect to pay: a valid bid for this customer when there is one, else the expected purchase.
     *
     * @return array{price: ?float, source: string}
     */
    public static function purchase(Product $product, ?string $company): array
    {
        $bid = $company ? app(BidMatcher::class)->validLines($product, $company)->first() : null;

        if ($bid) {
            return ['price' => (float) $bid->unit_price, 'source' => 'bid '.$bid->bid->number];
        }

        $expected = app(PurchasePrice::class)->forEan($product->ean)['expected'] ?? null;

        return ['price' => $expected !== null ? (float) $expected : null, 'source' => $expected !== null ? 'verwachte inkoop' : 'inkoop onbekend'];
    }
}
