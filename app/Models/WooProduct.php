<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a product looks like in WooCommerce right now: a mirror, refreshed by fetches and webhooks. */
class WooProduct extends Model
{
    protected $guarded = [];

    public const MATCH_STATUSES = [
        'ok' => 'Te koppelen',
        'linked' => 'Gekoppeld',
        'ean_suggested' => 'EAN gevonden',
        'no_ean' => 'Geen EAN',
        'duplicate_ean' => 'EAN dubbel in shop',
        'variable' => 'Variabel product',
        'other_type' => 'Ander producttype',
    ];

    protected function casts(): array
    {
        return [
            'regular_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'manage_stock' => 'boolean',
            'woo_modified_at' => 'datetime',
            'fetched_at' => 'datetime',
        ];
    }

    /** Tolerates a value that was stored JSON-encoded twice (bug in the first phase-4a version). */
    protected function managedMeta(): Attribute
    {
        return Attribute::make(
            get: function ($value) {
                $decoded = is_string($value) ? json_decode($value, true) : $value;

                if (is_string($decoded)) {
                    $decoded = json_decode($decoded, true);
                }

                return is_array($decoded) ? $decoded : [];
            },
            set: fn ($value) => is_array($value) ? json_encode($value) : $value,
        );
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function adminUrl(): ?string
    {
        $url = ShopConnection::current()?->url;

        return $url ? rtrim($url, '/')."/wp-admin/post.php?post={$this->woo_id}&action=edit" : null;
    }
}
