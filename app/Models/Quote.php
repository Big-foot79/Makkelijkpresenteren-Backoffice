<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A quote to a business customer (phase 5g). The extra discount is a coupon in the shop. */
class Quote extends Model
{
    use Concerns\RecordsChanges;

    protected $guarded = [];

    /** The secret part of the link never goes into the change history. */
    protected array $changeHistoryAlsoHidden = ['token'];

    public const STATUSES = [
        'draft' => 'Concept',
        'sent' => 'Verstuurd',
        'ordered' => 'Besteld',
        'expired' => 'Verlopen',
        'cancelled' => 'Ingetrokken',
    ];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'published_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(QuoteLine::class)->orderBy('sort')->orderBy('id');
    }

    protected static function booted(): void
    {
        static::creating(function (self $quote) {
            $quote->token ??= bin2hex(random_bytes(16));
            $quote->valid_until ??= today()->addDays(14);
            $quote->status ??= 'draft';

            if (! $quote->number) {
                $prefix = 'OFF-'.now()->format('Y').'-';
                $last = (int) Str::after((string) self::query()->where('number', 'like', $prefix.'%')->max('number'), $prefix);
                $quote->number = $prefix.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
            }
        });
    }

    /** The page in the shop where the customer sees and accepts the quote. */
    public function url(): ?string
    {
        $shop = ShopConnection::current()?->url;

        return $shop ? rtrim($shop, '/').'/?mp_offerte='.$this->token : null;
    }

    public function shopTotal(): float
    {
        return round($this->lines->sum(fn (QuoteLine $l) => $l->shopPrice() * $l->quantity), 2);
    }

    public function quoteTotal(): float
    {
        return round($this->lines->sum(fn (QuoteLine $l) => (float) $l->quote_price * $l->quantity), 2);
    }

    /** The coupon amount: what the customer gets off the shop prices. */
    public function discount(): float
    {
        return round(max(0, $this->shopTotal() - $this->quoteTotal()), 2);
    }

    /** Nightly: quotes past their date expire. */
    public static function expireOld(): int
    {
        return self::query()->whereIn('status', ['draft', 'sent'])->whereDate('valid_until', '<', today())->update(['status' => 'expired', 'updated_at' => now()]);
    }
}
