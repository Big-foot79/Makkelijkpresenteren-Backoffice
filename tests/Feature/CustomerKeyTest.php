<?php

namespace Tests\Feature;

use App\Http\Controllers\WooWebhookController;
use App\Jobs\FillCustomerKeys;
use App\Jobs\ProcessWooWebhook;
use App\Models\JobRun;
use App\Models\ShopConnection;
use App\Models\WooOrder;
use App\Shop\ShopSync;
use App\Support\CustomerKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Decision of 4 December 2026: customer number and key per order; no name, e-mail or address. Fictional data. */
class CustomerKeyTest extends TestCase
{
    use RefreshDatabase;

    private function order(int $id, int $customerId, string $email): void
    {
        (new ProcessWooWebhook('order.created', [
            'id' => $id, 'number' => (string) $id, 'status' => 'processing', 'total' => '100', 'customer_id' => $customerId,
            'billing' => ['company' => 'Voorbeeld B.V.', 'first_name' => 'Jan', 'last_name' => 'Jansen', 'email' => $email, 'address_1' => 'Straat 1'],
            'line_items' => [],
        ]))->handle(app(ShopSync::class));
    }

    public function test_repeat_customers_are_recognised_without_storing_who_they_are(): void
    {
        $this->order(1, 0, 'Inkoop@Voorbeeld.test');      // guest
        $this->order(2, 0, ' inkoop@voorbeeld.test ');    // same guest again
        $this->order(3, 42, 'iemand@anders.test');        // with an account

        [$a, $b, $c] = WooOrder::orderBy('woo_id')->get()->all();
        $this->assertNull($a->customer_id);
        $this->assertSame(42, (int) $c->customer_id);
        $this->assertSame($a->customer_key, $b->customer_key);
        $this->assertNotSame($a->customer_key, $c->customer_key);
        $this->assertSame(64, strlen($a->customer_key));
        $this->assertNotSame(hash('sha256', 'inkoop@voorbeeld.test'), $a->customer_key);   // keyed: not a plain hash

        // Nothing personal anywhere in the stored order.
        $row = json_encode(DB::table('woo_orders')->get());
        foreach (['inkoop@voorbeeld', 'Jansen', 'Straat 1'] as $personal) {
            $this->assertStringNotContainsStringIgnoringCase($personal, $row);
        }
    }

    public function test_older_orders_get_their_key_by_reading_the_shop(): void
    {
        ShopConnection::current()->update(['url' => 'https://shop.test', 'consumer_key' => 'ck', 'consumer_secret' => 'cs']);
        WooOrder::create(['woo_id' => 7, 'number' => '7']);
        Http::fake(['shop.test/*' => Http::response([['id' => 7, 'customer_id' => 5, 'billing' => ['email' => 'klant@voorbeeld.test']]], 200, ['X-WP-TotalPages' => '1'])]);

        (new FillCustomerKeys)->handle();

        $order = WooOrder::sole();
        $this->assertSame(5, (int) $order->customer_id);
        $this->assertSame(CustomerKey::for('klant@voorbeeld.test'), $order->customer_key);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
        $this->assertStringNotContainsString('klant@voorbeeld', (string) JobRun::latest('id')->value('log'));
    }

    public function test_the_queue_never_gets_personal_data(): void
    {
        $clean = WooWebhookController::orderWithoutPersonalData([
            'id' => 9, 'number' => '9', 'status' => 'processing', 'customer_id' => 0,
            'billing' => ['company' => 'Voorbeeld B.V.', 'first_name' => 'Jan', 'email' => 'jan@voorbeeld.test', 'phone' => '0612345678', 'address_1' => 'Straat 1'],
            'shipping' => ['address_1' => 'Straat 1'],
            'line_items' => [['product_id' => 5, 'sku' => 'X', 'name' => 'Scherm', 'quantity' => 1, 'total' => '10', 'meta_data' => []]],
            'meta_data' => [['key' => '_wc_order_attribution_utm_source', 'value' => 'google'], ['key' => '_billing_vat', 'value' => 'NL123']],
        ]);

        $json = json_encode($clean);
        foreach (['jan@voorbeeld', 'Jan', '0612345678', 'Straat 1', 'NL123'] as $personal) {
            $this->assertStringNotContainsString($personal, $json);
        }
        $this->assertSame(CustomerKey::for('jan@voorbeeld.test'), $clean['customer_key']);
        $this->assertSame('Voorbeeld B.V.', $clean['billing']['company']);
    }
}
