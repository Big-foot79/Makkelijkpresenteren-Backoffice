<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bid request to a manufacturer for one webshop order (phase 5d). */
class BidRequest extends Model
{
    use Concerns\RecordsChanges;

    protected $guarded = [];

    public const STATUSES = [
        'draft' => 'Klaar om te versturen',
        'sent' => 'Verstuurd',
        'received' => 'Bid ontvangen',
        'cancelled' => 'Vervallen',
    ];

    protected function casts(): array
    {
        return ['lines' => 'array', 'sent_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(WooOrder::class, 'woo_order_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function bid(): BelongsTo
    {
        return $this->belongsTo(Bid::class);
    }
}
