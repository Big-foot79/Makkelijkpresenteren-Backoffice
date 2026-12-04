<?php

namespace Tests\Feature;

use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Resources\Quotes\Pages\EditQuote;
use App\Jobs\ProcessWooWebhook;
use App\Models\Bid;
use App\Models\Product;
use App\Models\Quote;
use App\Models\ShopConnection;
use App\Models\Supplier;
use App\Models\User;
use App\Sales\QuotePublisher;
use App\Shop\ShopSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 5g: quotes with the extra discount as one coupon in the shop. Fictional customer and prices. */
class QuoteTest extends TestCase
{
    use RefreshDatabase;

    private Product $display;

    private Product $mount;

    protected function setUp(): void
    {
        parent::setUp();

        ShopConnection::current()->update(['url' => 'https://shop.test', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'is_active' => true]);
        Http::fake(['shop.test/wp-json/wc/v3/coupons*' => Http::response(['id' => 901])]);

        $this->display = Product::create(['name' => 'iiyama LH5541UHS', 'brand' => 'iiyama', 'sku' => 'LH5541UHS-B2', 'ean' => '4948570000555', 'woo_id' => 555, 'webshop_price' => 1000]);
        $this->mount = Product::create(['name' => 'Wandbeugel', 'sku' => 'WB-1', 'woo_id' => 556, 'webshop_price' => 100, 'sale_price' => 90]);
        $this->actingAs(User::factory()->create());
    }

    private function quote(): Quote
    {
        $quote = Quote::create(['company' => 'Voorbeeld B.V.', 'contact_name' => 'J. Jansen', 'contact_email' => 'Inkoop@Voorbeeld.test', 'message' => 'Zoals besproken.']);
        $quote->lines()->create(['product_id' => $this->display->id, 'quantity' => 4, 'quote_price' => 900]);
        $quote->lines()->create(['product_id' => $this->mount->id, 'quantity' => 4, 'quote_price' => 80]);

        return $quote;
    }

    public function test_number_token_and_amounts(): void
    {
        $quote = $this->quote()->load('lines.product');

        $this->assertSame('OFF-'.now()->format('Y').'-0001', $quote->number);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $quote->token);
        $this->assertSame(4360.0, $quote->shopTotal());     // 4 × 1000 + 4 × 90 (sale price)
        $this->assertSame(3920.0, $quote->quoteTotal());
        $this->assertSame(440.0, $quote->discount());
        $this->assertSame('https://shop.test/?mp_offerte='.$quote->token, $quote->url());
        $this->assertSame('OFF-'.now()->format('Y').'-0002', Quote::create(['contact_email' => 'x@y.test'])->number);
    }

    public function test_sending_creates_a_restricted_coupon_that_carries_the_quote(): void
    {
        $quote = $this->quote();
        app(QuotePublisher::class)->publish($quote, send: true);

        Http::assertSent(function (Request $r) use ($quote) {
            if ($r->method() !== 'POST' || ! str_ends_with($r->url(), '/coupons')) {
                return false;
            }
            $meta = collect($r['meta_data'])->pluck('value', 'key');
            $snapshot = json_decode($meta['_mp_quote'], true);

            return $r['discount_type'] === 'fixed_cart' && $r['amount'] === '440.00'
                && $r['product_ids'] === [555, 556] && $r['email_restrictions'] === ['inkoop@voorbeeld.test']
                && $r['usage_limit'] === 1 && $r['individual_use'] === true && $r['minimum_amount'] === '4359.95'
                && str_starts_with($r['date_expires'], $quote->valid_until->toDateString())
                && $meta['_mp_quote_token'] === $quote->token && isset($meta['_mp_quote_send'])
                && $snapshot['quote_total'] === 3920 && $snapshot['lines'][1]['shop_price'] === 90;
        });

        $quote->refresh();
        $this->assertSame('sent', $quote->status);
        $this->assertSame(901, (int) $quote->woo_coupon_id);
        $this->assertStringStartsWith(strtolower($quote->number).'-', $quote->coupon_code);

        // A change afterwards updates the same coupon, without a mail.
        $quote->lines()->where('product_id', $this->mount->id)->delete();
        app(QuotePublisher::class)->publish($quote->fresh());
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/coupons/901') && $r['amount'] === '400.00'
            && ! collect($r['meta_data'])->contains('key', '_mp_quote_send'));
    }

    public function test_nothing_is_written_while_writing_is_off_and_cancel_lets_the_coupon_expire(): void
    {
        $quote = $this->quote();
        ShopConnection::current()->update(['is_active' => false]);

        try {
            app(QuotePublisher::class)->publish($quote, send: true);
            $this->fail('Should refuse');
        } catch (\RuntimeException) {
        }
        Http::assertNothingSent();
        $this->assertSame('draft', $quote->fresh()->status);

        ShopConnection::current()->update(['is_active' => true]);
        app(QuotePublisher::class)->publish($quote, send: true);
        app(QuotePublisher::class)->cancel($quote->fresh());

        $this->assertSame('cancelled', $quote->fresh()->status);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['date_expires'] === today()->subDay()->toDateString());
    }

    public function test_an_order_with_the_coupon_marks_the_quote_ordered(): void
    {
        $quote = $this->quote();
        app(QuotePublisher::class)->publish($quote, send: true);
        $code = $quote->fresh()->coupon_code;

        (new ProcessWooWebhook('order.updated', [
            'id' => 9001, 'number' => '9001', 'status' => 'processing', 'total' => '4743.20',
            'billing' => ['company' => 'Voorbeeld B.V.'],
            'line_items' => [['product_id' => 555, 'quantity' => 4, 'total' => '3600']],
            'coupon_lines' => [['code' => strtoupper($code)]],
        ]))->handle(app(ShopSync::class));

        $this->assertSame('ordered', $quote->fresh()->status);
        $this->assertSame('9001', $quote->fresh()->woo_order_number);
    }

    public function test_screens_show_the_margin_on_a_bid_for_this_customer(): void
    {
        $bid = Bid::create(['end_customer' => 'Voorbeeld', 'supplier_id' => Supplier::where('code', 'also')->value('id'), 'valid_until' => today()->addMonth(), 'number' => 'QT1']);
        $bid->lines()->create(['product_id' => $this->display->id, 'min_quantity' => 1, 'unit_price' => 850]);

        Livewire::test(CreateQuote::class)
            ->fillForm(['company' => 'Voorbeeld B.V.', 'contact_email' => 'inkoop@voorbeeld.test', 'valid_until' => today()->addDays(14)->toDateString(),
                'lines' => [['product_id' => $this->display->id, 'quantity' => 2, 'quote_price' => 900]]])
            ->assertSee('inkoop € 850,00 (bid QT1)')
            ->assertSee('marge 5,6%')
            ->assertSee('onder de minimummarge van 10%')
            ->assertSee('coupon € 200,00')
            ->call('create')
            ->assertHasNoFormErrors();

        $quote = Quote::sole();
        Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])
            ->callAction('send')
            ->assertNotified('Offerte verstuurd');
        $this->assertSame('sent', $quote->fresh()->status);
    }
}
