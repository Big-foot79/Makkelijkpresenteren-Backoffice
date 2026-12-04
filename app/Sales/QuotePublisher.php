<?php

namespace App\Sales;

use App\Models\Quote;
use App\Models\QuoteLine;
use App\Shop\WooClient;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Puts a quote in the shop as one coupon. The coupon carries the quote (meta _mp_quote) for the quote page
 * of the bridge plugin; asking for a mail sets _mp_quote_send, and the plugin sends it with WooCommerce's
 * own mailer. Nothing is written while "Schrijven naar de webshop" is off.
 */
class QuotePublisher
{
    private function woo(): WooClient
    {
        return WooClient::make();
    }

    public function publish(Quote $quote, bool $send = false): void
    {
        $quote->loadMissing('lines.product');

        $missing = $quote->lines->filter(fn (QuoteLine $l) => ! $l->product?->woo_id);
        if ($missing->isNotEmpty()) {
            throw new RuntimeException('Niet in de webshop: '.$missing->map(fn ($l) => $l->product?->name)->implode(', ').'. Publiceer die producten eerst.');
        }

        if ($quote->lines->isEmpty()) {
            throw new RuntimeException('De offerte heeft nog geen producten.');
        }

        $quote->coupon_code ??= Str::lower($quote->number.'-'.Str::random(4));

        $payload = [
            'code' => $quote->coupon_code,
            'description' => "Offerte {$quote->number}".($quote->company ? " – {$quote->company}" : ''),
            'discount_type' => 'fixed_cart',
            'amount' => number_format($quote->discount(), 2, '.', ''),
            'individual_use' => true,
            'product_ids' => $quote->lines->map(fn ($l) => (int) $l->product->woo_id)->unique()->values()->all(),
            'email_restrictions' => [mb_strtolower($quote->contact_email)],
            'usage_limit' => 1,
            'usage_limit_per_user' => 1,
            // Only with (about) everything from the quote in the cart; a cent of room for rounding.
            'minimum_amount' => number_format(max(0, $quote->shopTotal() - 0.05), 2, '.', ''),
            'date_expires' => $quote->status === 'cancelled' ? today()->subDay()->toDateString() : $quote->valid_until->toDateString().'T23:59:59',
            'meta_data' => array_values(array_filter([
                ['key' => '_mp_quote_token', 'value' => $quote->token],
                ['key' => '_mp_quote', 'value' => json_encode($this->snapshot($quote), JSON_UNESCAPED_UNICODE)],
                $send ? ['key' => '_mp_quote_send', 'value' => (string) now()->getTimestamp()] : null,
            ])),
        ];

        $coupon = $quote->woo_coupon_id
            ? $this->woo()->update("coupons/{$quote->woo_coupon_id}", $payload)
            : $this->woo()->create('coupons', $payload);

        $quote->forceFill([
            'woo_coupon_id' => $coupon['id'] ?? $quote->woo_coupon_id,
            'published_at' => now(),
            'status' => $send && $quote->status === 'draft' ? 'sent' : $quote->status,
            'sent_at' => $send ? now() : $quote->sent_at,
        ])->save();
    }

    /** Withdraw: the coupon expires and the quote page says the quote is no longer valid. Nothing is deleted. */
    public function cancel(Quote $quote): void
    {
        $quote->status = 'cancelled';

        // With a coupon: first let it expire in the shop; publish() saves the status only when that worked.
        $quote->woo_coupon_id ? $this->publish($quote) : $quote->save();
    }

    /** What the quote page and the mail show. Prices excl. VAT, as in the shop. */
    private function snapshot(Quote $quote): array
    {
        return [
            'number' => $quote->number,
            'status' => $quote->status,
            'company' => $quote->company,
            'contact_name' => $quote->contact_name,
            'valid_until' => $quote->valid_until->toDateString(),
            'message' => $quote->message,
            'lines' => $quote->lines->map(fn (QuoteLine $l) => [
                'product_id' => (int) $l->product->woo_id,
                'name' => $l->product->name,
                'sku' => $l->product->sku,
                'quantity' => $l->quantity,
                'shop_price' => $l->shopPrice(),
                'quote_price' => (float) $l->quote_price,
            ])->values()->all(),
            'shop_total' => $quote->shopTotal(),
            'quote_total' => $quote->quoteTotal(),
            'discount' => $quote->discount(),
        ];
    }
}
