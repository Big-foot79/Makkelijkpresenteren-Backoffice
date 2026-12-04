<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWooWebhook;
use App\Models\ShopConnection;
use App\Support\CustomerKey;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives WooCommerce webhooks. Each delivery is signed with the webhook secret
 * (X-WC-Webhook-Signature = base64 HMAC-SHA256 of the raw body); unsigned or wrongly signed
 * requests are refused. The work itself happens on the queue, so the shop gets a quick 202.
 */
class WooWebhookController
{
    private const TOPICS = ['product.created', 'product.updated', 'product.deleted', 'product.restored', 'order.created', 'order.updated'];

    public function __invoke(Request $request): Response
    {
        $topic = (string) $request->header('X-WC-Webhook-Topic');

        // WooCommerce pings the URL once when a webhook is saved (body "webhook_id=…", no topic).
        if ($topic === '') {
            return response('ok', 200);
        }

        $secret = ShopConnection::current()?->webhook_secret;
        $signature = (string) $request->header('X-WC-Webhook-Signature');
        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), (string) $secret, true));

        if (blank($secret) || $signature === '' || ! hash_equals($expected, $signature)) {
            return response('invalid signature', 401);
        }

        if (in_array($topic, self::TOPICS, true) && is_array($payload = $request->json()->all())) {
            ProcessWooWebhook::dispatch($topic, str_starts_with($topic, 'order.') ? self::orderWithoutPersonalData($payload) : $payload);
        }

        return response('accepted', 202);
    }

    /**
     * Only what the backoffice uses of an order, before it goes into the queue (a failed job keeps its payload):
     * no name, e-mail, phone or address. The customer key is made here from the e-mail address.
     */
    public static function orderWithoutPersonalData(array $o): array
    {
        return [
            'id' => $o['id'] ?? null,
            'number' => $o['number'] ?? null,
            'status' => $o['status'] ?? null,
            'currency' => $o['currency'] ?? null,
            'total' => $o['total'] ?? null,
            'date_created_gmt' => $o['date_created_gmt'] ?? null,
            'customer_id' => $o['customer_id'] ?? null,
            'customer_key' => CustomerKey::for($o['billing']['email'] ?? null),
            'billing' => ['company' => $o['billing']['company'] ?? null],
            'line_items' => collect($o['line_items'] ?? [])->map(fn ($l) => collect($l)->only(['product_id', 'sku', 'name', 'quantity', 'total'])->all())->all(),
            'coupon_lines' => collect($o['coupon_lines'] ?? [])->map(fn ($c) => ['code' => $c['code'] ?? null])->all(),
            'meta_data' => collect($o['meta_data'] ?? [])->filter(fn ($m) => str_starts_with((string) ($m['key'] ?? ''), '_wc_order_attribution_') || in_array($m['key'] ?? '', ['_gclid', 'gclid'], true))
                ->map(fn ($m) => ['key' => $m['key'], 'value' => $m['value'] ?? null])->values()->all(),
        ];
    }
}
