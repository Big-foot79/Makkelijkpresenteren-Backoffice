<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A project bid for one end customer (phase 5). */
class Bid extends Model
{
    use Concerns\RecordsChanges;

    protected $guarded = [];

    public const STATUSES = [
        'active' => 'Geldig',
        'ordered' => 'Besteld',
        'expired' => 'Verlopen',
        'cancelled' => 'Vervallen',
    ];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'single_delivery' => 'boolean'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BidLine::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function inboundMail(): BelongsTo
    {
        return $this->belongsTo(InboundMail::class);
    }

    /** Usable now: active and not past its date. */
    public function scopeValid(Builder $query): void
    {
        $query->where('status', 'active')->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', today()));
    }

    /** Nightly: active bids past their date become expired. */
    public static function expireOld(): int
    {
        return self::query()->where('status', 'active')->whereDate('valid_until', '<', today())->update(['status' => 'expired', 'updated_at' => now()]);
    }

    /** Customer names compared without legal form and punctuation: "Gemeente X B.V." = "gemeente x". */
    public static function normalizeCustomer(?string $name): string
    {
        $name = mb_strtolower((string) $name);
        $name = preg_replace('/\b(b\.?\s?v\.?|n\.?\s?v\.?|v\.?\s?o\.?\s?f\.?|holding|stichting)\b/u', ' ', $name);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name));
    }
}
