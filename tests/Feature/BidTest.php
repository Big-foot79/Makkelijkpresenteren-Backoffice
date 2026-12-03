<?php

namespace Tests\Feature;

use App\Filament\Resources\Bids\Pages\CreateBid;
use App\Filament\Resources\Bids\Pages\ListBids;
use App\Filament\Resources\Products\ProductResource;
use App\Jobs\ProcessWooWebhook;
use App\Models\Bid;
use App\Models\BidLine;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\Task;
use App\Models\User;
use App\Pricing\BidMatcher;
use App\Shop\ShopSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 5: project bids per end customer. Fictional customers and prices. */
class BidTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $also;

    private Product $display;

    protected function setUp(): void
    {
        parent::setUp();

        $this->also = Supplier::where('code', 'also')->sole();
        $this->display = Product::create(['name' => 'iiyama LH5541UHS', 'ean' => '4948570000555', 'sku' => 'LH5541UHS-B2', 'woo_id' => 555, 'webshop_price' => 1100]);
        SupplierItem::create(['supplier_id' => $this->also->id, 'sku' => 'A-555', 'ean' => '4948570000555', 'net_price' => 900, 'is_listed' => true]);
    }

    private function bid(array $extra = [], array $line = []): Bid
    {
        $bid = Bid::create($extra + ['number' => 'QT-1001', 'brand' => 'iiyama', 'supplier_id' => $this->also->id, 'end_customer' => 'Gemeente Voorbeeld B.V.', 'valid_until' => today()->addMonth()]);
        $bid->lines()->create($line + ['mpn' => 'LH5541UHS-B2', 'min_quantity' => 5, 'unit_price' => 760]);

        return $bid;
    }

    public function test_a_line_links_the_product_and_remembers_the_normal_price_for_the_kick_back(): void
    {
        $line = $this->bid()->lines()->sole();

        $this->assertSame($this->display->id, $line->product_id);   // by part number = SKU
        $this->assertSame('4948570000555', $line->ean);
        $this->assertSame('900.00', $line->distributor_price);
        $this->assertSame(140.0, $line->kickBack());
    }

    public function test_bids_expire_and_only_valid_ones_count(): void
    {
        $old = $this->bid(['number' => 'QT-OLD', 'valid_until' => today()->subDay()]);
        $this->bid();

        $this->assertSame(1, Bid::expireOld());
        $this->assertSame('expired', $old->fresh()->status);
        $this->assertSame(['QT-1001'], Bid::valid()->pluck('number')->all());
    }

    public function test_a_new_order_of_the_same_customer_gets_a_task_with_the_conditions(): void
    {
        $bid = $this->bid();
        $order = fn (string $id, string $company, int $qty) => (new ProcessWooWebhook('order.created', [
            'id' => $id, 'number' => $id, 'status' => 'processing', 'total' => '1000',
            'billing' => ['company' => $company],
            'line_items' => [['product_id' => 555, 'sku' => 'LH5541UHS-B2', 'name' => 'iiyama', 'quantity' => $qty, 'total' => '1000']],
        ]))->handle(app(ShopSync::class));

        $order('5001', 'Gemeente Voorbeeld', 3);
        $order('5002', 'Bakkerij Anders', 10);    // other customer: nothing
        $order('5001', 'Gemeente Voorbeeld', 3);   // same order again (update): no second task

        $task = Task::sole();
        $this->assertSame('Geldige bid voor order 5001: Gemeente Voorbeeld B.V.', $task->title);
        $this->assertStringContainsString('€ 760,00 per stuk', $task->description);
        $this->assertStringContainsString('de order heeft 3 stuks, de bid geldt vanaf 5', $task->description);
        $this->assertStringContainsString('in één keer afnemen', $task->description);
        $this->assertSame($bid->id, $task->subject_id);
    }

    public function test_short_or_different_names_do_not_match(): void
    {
        $this->assertSame('gemeente voorbeeld', Bid::normalizeCustomer('Gemeente Voorbeeld B.V.'));
        $this->bid(['end_customer' => 'ACME']);

        $this->assertCount(0, app(BidMatcher::class)->validLines($this->display, 'ACME Holding Noord'));
        $this->assertCount(1, app(BidMatcher::class)->validLines($this->display, 'Acme B.V.'));
    }

    public function test_screens(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateBid::class)
            ->fillForm([
                'number' => 'QT-2002', 'supplier_id' => $this->also->id, 'brand' => 'iiyama', 'end_customer' => 'School Voorbeeld',
                'valid_until' => today()->addWeeks(6)->toDateString(), 'status' => 'active',
                'lines' => [['ean' => '4948570000555', 'min_quantity' => 10, 'unit_price' => 740]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $line = BidLine::sole();
        $this->assertSame($this->display->id, $line->product_id);

        Livewire::test(ListBids::class)->assertSee('School Voorbeeld')->assertSee('iiyama LH5541UHS (10× € 740,00)');
        $this->get(ProductResource::getUrl('view', ['record' => $this->display]))
            ->assertOk()->assertSee('Geldige bids')->assertSee('School Voorbeeld: € 740,00 vanaf 10 st., ALSO');
    }
}
