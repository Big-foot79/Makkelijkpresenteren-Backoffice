<?php

namespace Tests\Feature;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Filament\Resources\Bids\Pages\EditBid;
use App\Filament\Resources\KickBacks\Pages\ListKickBacks;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Models\Bid;
use App\Models\BidLine;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\Task;
use App\Models\User;
use App\Pricing\KickBackExport;
use App\Support\Spreadsheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 5e: what was ordered against a bid, and the kick-back to claim. Fictional data. */
class KickBackTest extends TestCase
{
    use RefreshDatabase;

    private Bid $bid;

    protected function setUp(): void
    {
        parent::setUp();

        $also = Supplier::where('code', 'also')->sole();
        Product::create(['name' => 'iiyama LH6575UHS', 'brand' => 'iiyama', 'sku' => 'LH6575UHS-B2AG', 'ean' => '4948570000657']);
        SupplierItem::create(['supplier_id' => $also->id, 'sku' => 'A-657', 'ean' => '4948570000657', 'net_price' => 990, 'is_listed' => true]);

        $this->bid = Bid::create(['number' => 'QT80340001', 'brand' => 'iiyama', 'supplier_id' => $also->id, 'end_customer' => 'Voorbeeld', 'valid_until' => today()->addWeeks(2), 'woo_order_number' => '8001']);
        $this->bid->lines()->create(['mpn' => 'LH6575UHS-B2AG', 'min_quantity' => 1, 'unit_price' => 843.76]);
        $this->actingAs(User::factory()->create());
    }

    public function test_ordering_from_the_task_records_quantities_and_closes_it(): void
    {
        $task = Task::create(['kind' => TaskKind::Other, 'status' => TaskStatus::Open, 'title' => 'Bid ontvangen', 'subject_type' => $this->bid->getMorphClass(), 'subject_id' => $this->bid->id]);

        Livewire::test(ViewTask::class, ['record' => $task->getRouteKey()])
            ->callAction('bid_ordered', ['ordered_at' => '2026-12-04', 'lines' => [['id' => $this->bid->lines()->value('id'), 'quantity_ordered' => 2]]])
            ->assertHasNoActionErrors();

        $line = BidLine::sole();
        $this->assertSame(2, $line->quantity_ordered);
        $this->assertSame('2026-12-04', $line->ordered_at->toDateString());
        $this->assertSame('990.00', $line->distributor_price);
        $this->assertSame(292.48, $line->kickBackTotal());   // (990 - 843,76) × 2
        $this->assertSame('ordered', $this->bid->fresh()->status);
        $this->assertSame(TaskStatus::Done, $task->fresh()->status);
    }

    public function test_overview_excel_and_marking_as_claimed(): void
    {
        $this->bid->lines()->update(['quantity_ordered' => 2, 'ordered_at' => '2026-12-04']);
        $line = BidLine::sole();

        Livewire::test(ListKickBacks::class)
            ->assertSee('Nog te claimen: ALSO € 292,48')
            ->assertCanSeeTableRecords([$line])
            ->callTableBulkAction('mark_claimed', [$line], ['reference' => 'Claim december'])
            ->assertCanNotSeeTableRecords([$line]);   // default filter: still to claim

        $this->assertSame('Claim december', $line->fresh()->claim_reference);

        Livewire::test(ListKickBacks::class)->filterTable('claimed', null)
            ->callTableBulkAction('export', [$line])
            ->assertFileDownloaded('kick-back-'.now()->format('Y-m-d').'.xlsx');

        $path = app(KickBackExport::class)->write(BidLine::with('bid.supplier', 'product')->get());
        $rows = iterator_to_array(Spreadsheet::rows($path), false);
        $this->assertSame(KickBackExport::HEADERS, $rows[0]);
        $this->assertSame(['ALSO', 'QT80340001', 'Voorbeeld', '8001', '04-12-2026', 'iiyama', 'LH6575UHS-B2AG'], array_slice($rows[1], 0, 7));
        $this->assertEquals(292.48, end($rows)[13]);
        unlink($path);
    }

    public function test_order_action_on_the_bid_screen(): void
    {
        Livewire::test(EditBid::class, ['record' => $this->bid->getRouteKey()])->assertActionVisible('bid_ordered');
    }
}
