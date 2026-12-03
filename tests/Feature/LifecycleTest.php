<?php

namespace Tests\Feature;

use App\Enums\TaskKind;
use App\Filament\Resources\PriceLists\Pages\EditPriceList;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Jobs\CheckLifecycle;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ShopConnection;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\Task;
use App\Models\User;
use App\Models\WooProduct;
use App\Shop\ShopSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 4e: nothing is deleted; proposals, phase A (phase out), phase B (archive with 301). Fictional data. */
class LifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $td;

    /** @var list<array> */
    private array $writes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->td = Supplier::where('code', 'tdsynnex')->sole();
        ShopConnection::current()->update(['url' => 'https://shop.test', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'is_active' => true]);

        Http::fake(function (Request $request) {
            $this->writes[] = ['url' => $request->url(), 'data' => $request->data()];

            return Http::response(['id' => 1]);
        });
    }

    private function product(string $ean, array $extra = []): Product
    {
        static $woo = 100;
        $product = Product::create($extra + ['ean' => $ean, 'name' => "Product {$ean}", 'brand' => 'iiyama', 'sku' => "SKU-{$ean}", 'woo_id' => ++$woo, 'content_status' => 'published']);
        WooProduct::create(['woo_id' => $product->woo_id, 'product_id' => $product->id, 'permalink' => "https://shop.test/p/{$product->sku}"]);

        return $product;
    }

    private function check(): void
    {
        (new CheckLifecycle)->handle();
    }

    public function test_a_product_no_supplier_carries_is_proposed_after_the_waiting_time(): void
    {
        $gone = $this->product('4948570000001');
        $eol = $this->product('4948570000002');
        $fine = $this->product('4948570000003');
        $successor = $this->product('4948570000004');
        SupplierItem::create(['supplier_id' => $this->td->id, 'sku' => 'A', 'ean' => '4948570000002', 'status' => 'eol', 'follower_sku' => 'D', 'is_listed' => true]);
        SupplierItem::create(['supplier_id' => $this->td->id, 'sku' => 'D', 'ean' => '4948570000004', 'is_listed' => true]);
        SupplierItem::create(['supplier_id' => $this->td->id, 'sku' => 'C', 'ean' => '4948570000003', 'is_listed' => true]);

        $this->check();
        $this->assertNotNull($gone->fresh()->unavailable_since);
        $this->assertNull($gone->fresh()->phase_out_proposed_at);   // not yet: waiting time

        $this->travel(15)->days();
        $this->check();

        $this->assertSame('Geen enkele leverancier voert dit product nog', $gone->fresh()->phase_out_reason);
        $this->assertSame('Bij alle leveranciers end of life of niet leverbaar', $eol->fresh()->phase_out_reason);
        $this->assertSame($successor->id, $eol->fresh()->successor_id);   // the supplier's follower
        $this->assertNull($fine->fresh()->phase_out_proposed_at);
        $this->assertNull($successor->fresh()->unavailable_since);

        $task = Task::where('kind', TaskKind::Approval)->sole();
        $this->assertSame('2 producten voorgesteld om uit te faseren', $task->title);

        // Back at a supplier: the proposal goes away.
        SupplierItem::create(['supplier_id' => $this->td->id, 'sku' => 'B', 'ean' => '4948570000001', 'is_listed' => true]);
        $this->check();
        $this->assertNull($gone->fresh()->phase_out_proposed_at);
        $this->assertSame('1 producten voorgesteld om uit te faseren', $task->fresh()->title);
    }

    public function test_a_midwich_style_list_keeps_a_product_available(): void
    {
        $product = $this->product('4948570000009');
        $list = PriceList::create(['name' => 'Midwich', 'file_path' => 'x.csv', 'status' => 'imported', 'assume_available' => true]);
        $list->items()->create(['ean' => '4948570000009', 'purchase_price' => 100]);

        $this->check();

        $this->assertNull($product->fresh()->unavailable_since);
    }

    public function test_phase_out_archive_and_reactivate_change_the_shop_as_decided(): void
    {
        $product = $this->product('4948570000011', ['webshop_price' => 500, 'availability' => 'unknown']);
        $successor = $this->product('4948570000012');
        $this->actingAs(User::factory()->create());
        Queue::fake();

        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('phase_out', ['successor_id' => $successor->id]);

        $product->refresh();
        $this->assertSame('phasing_out', $product->lifecycle);
        $put = collect($this->writes)->last();
        $this->assertSame('hidden', $put['data']['catalog_visibility']);
        $this->assertContains(['key' => '_mp_successor_url', 'value' => 'https://shop.test/p/SKU-4948570000012'], $put['data']['meta_data']);

        // Without stock at any supplier it can no longer be ordered.
        $state = app(ShopSync::class)->desiredState($product);
        $this->assertSame('outofstock', $state['stock_status']);
        $this->assertSame('Niet meer leverbaar', $state['_mp_stock_label']);

        // With stock it stays orderable.
        $product->availability = 'limited';
        $this->assertSame('instock', app(ShopSync::class)->desiredState($product)['stock_status']);

        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])->callAction('archive');
        $this->assertSame('archived', $product->fresh()->lifecycle);
        $this->assertContains(['key' => '_mp_redirect_url', 'value' => 'https://shop.test/p/SKU-4948570000012'], collect($this->writes)->last()['data']['meta_data']);

        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])->callAction('reactivate');
        $this->assertNull($product->fresh()->lifecycle);
        $this->assertSame('visible', collect($this->writes)->last()['data']['catalog_visibility']);
    }

    public function test_after_the_waiting_months_it_is_ready_to_archive_and_shows_in_the_tab(): void
    {
        $product = $this->product('4948570000021', ['lifecycle' => 'phasing_out', 'lifecycle_changed_at' => now()->subMonths(7)]);
        $this->actingAs(User::factory()->create());

        $this->check();

        $this->assertSame('1 klaar om te archiveren', Task::where('kind', TaskKind::Approval)->sole()->title);
        Livewire::test(ListProducts::class)->set('activeTab', 'archive')->assertCanSeeTableRecords([$product]);
    }

    public function test_a_range_list_shows_what_is_gone_and_what_is_new(): void
    {
        $onList = $this->product('4948570000031');
        $offList = $this->product('4948570000032');
        $otherBrand = $this->product('8712345678906', ['brand' => 'Samsung']);
        $list = PriceList::create(['name' => 'iiyama assortiment', 'brand' => 'iiyama', 'file_path' => 'x.csv', 'status' => 'imported', 'is_range' => true]);
        $list->items()->create(['ean' => '4948570000031', 'mpn' => 'X', 'msrp' => 1]);
        $new = $list->items()->create(['ean' => '4948570000099', 'mpn' => 'NEW-1', 'description' => 'Nieuw scherm', 'msrp' => 1]);

        $this->actingAs(User::factory()->create());
        Queue::fake();

        Livewire::test(EditPriceList::class, ['record' => $list->getRouteKey()])
            ->assertActionHasLabel('range_missing', 'Niet meer op de lijst (1)')
            ->callAction('range_missing')
            ->callAction('range_new', ['items' => [$new->id]]);

        $this->assertSame('Niet meer in assortimentslijst iiyama assortiment', $offList->fresh()->phase_out_reason);
        $this->assertNull($onList->fresh()->phase_out_proposed_at);
        $this->assertNull($otherBrand->fresh()->phase_out_proposed_at);
        $this->assertSame('concept', Product::where('ean', '4948570000099')->value('content_status'));
    }
}
