<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One article in a bid: minimum quantity and the bid price excl. VAT. */
class BidLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:2', 'distributor_price' => 'decimal:2', 'ordered_at' => 'date', 'claimed_at' => 'datetime'];
    }

    public function bid(): BelongsTo
    {
        return $this->belongsTo(Bid::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected static function booted(): void
    {
        static::saving(function (self $line) {
            // Link the product by EAN, or by the manufacturer's part number as SKU.
            if (! $line->product_id && ($line->ean || $line->mpn)) {
                $line->product_id = Product::query()
                    ->when($line->ean, fn ($q) => $q->where('ean', $line->ean), fn ($q) => $q->where('sku', $line->mpn))
                    ->value('id');
            }

            $line->ean ??= $line->product?->ean;

            // The normal price at this supplier when the bid came in: the base for the kick-back (5e).
            if ($line->distributor_price === null && $line->ean && ($supplierId = $line->bid?->supplier_id)) {
                $line->distributor_price = SupplierItem::query()->where('supplier_id', $supplierId)->where('ean', $line->ean)->value('net_price');
            }
        });
    }

    /** Total kick-back for what was ordered. */
    public function kickBackTotal(): ?float
    {
        return $this->kickBack() !== null && $this->quantity_ordered ? round($this->kickBack() * $this->quantity_ordered, 2) : null;
    }

    /** Kick-back per piece: normal distributor price minus bid price. */
    public function kickBack(): ?float
    {
        return $this->distributor_price !== null ? round((float) $this->distributor_price - (float) $this->unit_price, 2) : null;
    }
}
