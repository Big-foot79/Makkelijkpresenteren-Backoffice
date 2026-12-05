<?php

namespace Tests\Feature;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Jobs\CheckMargins;
use App\Jobs\SyncShopProducts;
use App\Models\BrandTerm;
use App\Models\JobRun;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\Task;
use App\Models\User;
use App\Pricing\MarginCheck;
use App\Pricing\PriceListImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** Shop products below the minimum margin, on agreed purchase prices only. Fictional data. */
class MarginCheckTest extends TestCase
{
    use RefreshDatabase;

    private Product $low;

    private Product $fine;

    private Product $distributorOnly;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::write('quote.min_margin', '10');
        BrandTerm::create(['brand' => 'Voorbeeld', 'discount_percent' => 15]);

        $list = PriceList::create(['name' => 'Voorbeeld november', 'brand' => 'Voorbeeld', 'file_path' => 'mail', 'status' => 'imported', 'valid_from' => today()->subMonth()]);
        $list->items()->create(['ean' => '4900000000011', 'mpn' => 'VB-32', 'msrp' => 453.72]); // advice price went up
        $list->items()->create(['ean' => '4900000000028', 'mpn' => 'VB-50', 'msrp' => 742.98]);

        $this->low = Product::create(['name' => 'Voorbeeld VB-32', 'brand' => 'Voorbeeld', 'ean' => '4900000000011', 'woo_id' => 1, 'webshop_price' => 370]);
        $this->fine = Product::create(['name' => 'Voorbeeld VB-50', 'brand' => 'Voorbeeld', 'ean' => '4900000000028', 'woo_id' => 2, 'webshop_price' => 738.84]);

        // Only a distributor price, and that one would look bad: not judged (bids make it unreliable).
        $supplier = Supplier::create(['name' => 'Distri', 'code' => 'distri', 'is_active' => true]);
        SupplierItem::create(['supplier_id' => $supplier->id, 'sku' => 'D-1', 'ean' => '4900000000035', 'net_price' => 260, 'is_listed' => true]);
        $this->distributorOnly = Product::create(['name' => 'Ander merk monitor', 'brand' => 'Anders', 'ean' => '4900000000035', 'woo_id' => 3, 'webshop_price' => 265]);
    }

    private function check(): string
    {
        return JobRun::track('pricing.margin_check', 'Controle minimummarge', fn (JobRun $run) => app(MarginCheck::class)->run($run));
    }

    public function test_only_agreed_purchase_prices_count(): void
    {
        $summary = $this->check();

        $this->assertStringContainsString('3 producten gecontroleerd: 1 onder 10% marge (1 nieuw); 1 alleen met distributeursprijs', $summary);
        $this->assertNotNull($this->low->fresh()->margin_low_since);
        $this->assertSame(385.66, $this->low->fresh()->margin_check['agreed']);
        $this->assertSame(453.72, $this->low->fresh()->margin_check['msrp']);
        $this->assertNull($this->fine->fresh()->margin_low_since);
        $this->assertNull($this->distributorOnly->fresh()->margin_low_since);
        $this->assertSame('distributor', $this->distributorOnly->fresh()->margin_check['source']);

        $task = Task::where('kind', TaskKind::PriceDeviation)->sole();
        $this->assertSame('1 producten onder 10% marge', $task->title);
        $this->assertStringContainsString('1 producten hebben alleen een distributeursprijs', $task->description);
    }

    public function test_price_to_advice_price_goes_to_the_shop_and_closes_the_task(): void
    {
        Queue::fake();
        $this->check();
        $this->actingAs(User::factory()->create());

        Livewire::test(ListProducts::class, ['activeTab' => 'margin_low'])
            ->assertCanSeeTableRecords([$this->low])
            ->assertCanNotSeeTableRecords([$this->fine])
            ->callTableBulkAction('to_advice_price', [$this->low]);

        $this->assertSame('453.72', (string) $this->low->fresh()->webshop_price);
        Queue::assertPushed(SyncShopProducts::class);
        $this->assertSame(TaskStatus::Done, Task::where('kind', TaskKind::PriceDeviation)->sole()->status);

        $this->check();
        $this->assertNull($this->low->fresh()->margin_low_since);
    }

    public function test_an_accepted_low_margin_returns_only_when_the_purchase_price_changes(): void
    {
        $this->check();
        $this->actingAs(User::factory()->create());
        Livewire::test(ListProducts::class, ['activeTab' => 'margin_low'])->callTableBulkAction('accept_margin', [$this->low]);

        $this->check();
        $this->assertNull($this->low->fresh()->margin_low_since);

        BrandTerm::where('brand', 'Voorbeeld')->update(['discount_percent' => 12]);
        $this->check();
        $this->assertNotNull($this->low->fresh()->margin_low_since);
    }

    public function test_reading_a_price_list_queues_the_check(): void
    {
        Queue::fake();
        $list = PriceList::create(['name' => 'Voorbeeld december', 'brand' => 'Voorbeeld', 'file_path' => 'mail', 'status' => 'uploaded']);
        JobRun::track('pricelist.mail', 'test', fn (JobRun $run) => app(PriceListImporter::class)->store($list, [
            ['ean' => '4900000000011', 'mpn' => 'VB-32', 'description' => null, 'msrp' => 460.0, 'purchase_price' => null, 'note' => null],
        ], $run));

        Queue::assertPushed(CheckMargins::class);
    }

    public function test_a_distributor_price_list_is_not_an_agreement_but_a_brand_list_is(): void
    {
        // Distributor list (no brand): would give -65%, but it is not an agreement.
        $distri = PriceList::create(['name' => 'Distributeurslijst', 'brand' => null, 'file_path' => 'x.xlsx', 'status' => 'imported']);
        $distri->items()->create(['ean' => '4900000000042', 'purchase_price' => 364]);
        $product = Product::create(['name' => 'Scherm 10 inch', 'brand' => 'Anders', 'ean' => '4900000000042', 'woo_id' => 4, 'webshop_price' => 220]);

        $this->check();
        $this->assertNull($product->fresh()->margin_low_since);
        $this->assertSame('distributor', $product->fresh()->margin_check['source']);

        // A brand's own list (bid) with a higher price than the distributor list still counts.
        $brand = PriceList::create(['name' => 'Anders bid', 'brand' => 'Anders', 'file_path' => 'y.xlsx', 'status' => 'imported']);
        $brand->items()->create(['ean' => '4900000000042', 'purchase_price' => 380]);

        $this->check();
        $this->assertNotNull($product->fresh()->margin_low_since);
        $this->assertEquals(380, $product->fresh()->margin_check['agreed']);
    }
}
