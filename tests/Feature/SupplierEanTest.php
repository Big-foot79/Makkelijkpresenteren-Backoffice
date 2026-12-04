<?php

namespace Tests\Feature;

use App\Enums\JobRunStatus;
use App\Jobs\CheckLifecycle;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\SupplierStock;
use App\Pricing\PurchasePrice;
use App\Suppliers\StockAvailability;
use App\Suppliers\SupplierEanMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R2: a distributor lists the same product under another EAN (same part number and brand). Fictional EANs. */
class SupplierEanTest extends TestCase
{
    use RefreshDatabase;

    private Product $board;

    protected function setUp(): void
    {
        parent::setUp();

        $also = Supplier::where('code', 'also')->sole();
        $run = JobRun::create(['type' => 'import.stock', 'label' => 'Voorraad', 'status' => JobRunStatus::Succeeded]);
        $also->update(['current_stock_run_id' => $run->id, 'stock_as_of' => now()]);

        // The shop has the EAN of the manufacturer's site; ALSO lists another one for the same part number.
        $this->board = Product::create(['name' => 'LG 65XX3 interactive whiteboard', 'brand' => 'LG', 'sku' => '65XX3-B', 'ean' => '0195000000017', 'woo_id' => 1, 'webshop_price' => 1400]);
        SupplierItem::create(['supplier_id' => $also->id, 'sku' => 'A-1', 'ean' => '8806000000990', 'mpn' => '65XX3-B', 'brand' => 'LG Electronics', 'net_price' => 1005, 'is_listed' => true]);
        SupplierStock::create(['supplier_id' => $also->id, 'job_run_id' => $run->id, 'sku' => 'A-1', 'quantity' => 2]);
        // Same part number, other brand: not the same product.
        SupplierItem::create(['supplier_id' => $also->id, 'sku' => 'A-2', 'ean' => '4000000000017', 'mpn' => '65XX3-B', 'brand' => 'Iemand Anders', 'net_price' => 10, 'is_listed' => true]);
    }

    public function test_other_eans_are_found_and_count_for_stock_and_purchase(): void
    {
        $this->assertSame(1, app(SupplierEanMatcher::class)->refresh());
        $this->board->refresh();
        $this->assertSame(['8806000000990'], $this->board->supplier_eans);   // brand "LG Electronics" is LG; the other brand not

        $this->assertSame('limited', app(StockAvailability::class)->forProduct($this->board)['status']);
        $this->assertSame(1005.0, app(PurchasePrice::class)->forProduct($this->board)['expected']);

        // Without the other EAN it would be unknown and without purchase price.
        $this->assertSame('unknown', app(StockAvailability::class)->forEans(['0195000000017'])->get('0195000000017')['status']);
    }

    public function test_the_lifecycle_check_does_not_propose_it(): void
    {
        $this->board->update(['unavailable_since' => today()->subDays(20)]);
        (new CheckLifecycle)->handle();

        $this->assertNull($this->board->fresh()->phase_out_proposed_at);
        $this->assertNull($this->board->fresh()->unavailable_since);
    }
}
