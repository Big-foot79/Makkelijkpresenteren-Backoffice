<?php

namespace Tests\Feature;

use App\Enums\JobRunStatus;
use App\Enums\TaskStatus;
use App\Filament\Resources\BidRequests\Pages\ListBidRequests;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Jobs\ProcessWooWebhook;
use App\Models\Bid;
use App\Models\BidRequest;
use App\Models\BrandTerm;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\SupplierStock;
use App\Models\Task;
use App\Models\User;
use App\Shop\ShopSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 5d: a bid request for every paid iiyama order, sent only after approval. Fictional data. */
class BidRequestTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $also;

    private Supplier $td;

    protected function setUp(): void
    {
        parent::setUp();

        $this->also = Supplier::where('code', 'also')->sole();
        $this->td = Supplier::where('code', 'tdsynnex')->sole();
        BrandTerm::create(['brand' => 'iiyama', 'bid_source' => 'mail', 'bid_email' => 'bids@iiyama.test']);

        Product::create(['name' => 'iiyama LH5541UHS', 'brand' => 'iiyama', 'ean' => '4948570000555', 'sku' => 'LH5541UHS-B2', 'woo_id' => 555]);
        Product::create(['name' => 'Samsung QM55', 'brand' => 'Samsung', 'ean' => '8806094000001', 'sku' => 'LH55QMC', 'woo_id' => 600]);

        // ALSO has 2, TD Synnex 10 of the iiyama.
        foreach ([[$this->also, 2], [$this->td, 10]] as [$supplier, $qty]) {
            $run = JobRun::create(['type' => 'import.stock', 'label' => 'Voorraad', 'status' => JobRunStatus::Succeeded]);
            $supplier->update(['current_stock_run_id' => $run->id]);
            SupplierItem::create(['supplier_id' => $supplier->id, 'sku' => "S-{$supplier->code}", 'ean' => '4948570000555', 'net_price' => 900, 'is_listed' => true]);
            SupplierStock::create(['supplier_id' => $supplier->id, 'job_run_id' => $run->id, 'sku' => "S-{$supplier->code}", 'quantity' => $qty]);
        }

        Setting::write('mail.tenant_id', 't');
        Setting::write('mail.client_id', 'c');
        Setting::write('mail.client_secret', 's', secret: true);
        Setting::write('mail.mailbox', 'bids@voorbeeld.nl');
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok']),
            'graph.microsoft.com/*' => Http::response(null, 202),
        ]);
    }

    private function order(string $status, int $iiyama = 3, string $id = '7001', string $company = 'Gemeente Voorbeeld'): void
    {
        (new ProcessWooWebhook('order.updated', [
            'id' => $id, 'number' => $id, 'status' => $status, 'total' => '5000',
            'billing' => ['company' => $company],
            'line_items' => [
                ['product_id' => 555, 'sku' => 'LH5541UHS-B2', 'name' => 'iiyama', 'quantity' => $iiyama, 'total' => '3000'],
                ['product_id' => 600, 'sku' => 'LH55QMC', 'name' => 'Samsung', 'quantity' => 1, 'total' => '2000'],
            ],
        ]))->handle(app(ShopSync::class));
    }

    public function test_a_paid_order_gets_one_prepared_request_with_the_supplier_that_has_stock(): void
    {
        $this->order('pending');
        $this->assertSame(0, BidRequest::count());   // not paid yet

        $this->order('processing');
        $this->order('processing');                   // same order again: still one

        $request = BidRequest::sole();
        $this->assertSame('iiyama', $request->brand);
        $this->assertSame([['product_id' => 1, 'name' => 'iiyama LH5541UHS', 'mpn' => 'LH5541UHS-B2', 'ean' => '4948570000555', 'quantity' => 3]], $request->lines);   // Samsung not
        $this->assertSame($this->td->id, $request->supplier_id);   // ALSO has only 2
        $this->assertSame('bids@iiyama.test', $request->mail_to);
        $this->assertStringContainsString('Eindklant: Gemeente Voorbeeld', $request->body);
        $this->assertStringContainsString('- 3 × LH5541UHS-B2 – iiyama LH5541UHS (EAN 4948570000555)', $request->body);
        $this->assertStringContainsString('graag de bevestiging via TD Synnex', $request->body);
        $this->assertSame('Bid aanvragen bij iiyama voor order 7001: Gemeente Voorbeeld', Task::sole()->title);

        Http::assertNothingSent();   // nothing leaves without approval
    }

    public function test_with_enough_stock_at_also_also_is_chosen(): void
    {
        $this->order('processing', iiyama: 2);
        $this->assertSame($this->also->id, BidRequest::sole()->supplier_id);
    }

    public function test_a_valid_bid_or_a_minimum_quantity_means_no_request(): void
    {
        $bid = Bid::create(['end_customer' => 'Gemeente Voorbeeld B.V.', 'supplier_id' => $this->also->id, 'valid_until' => today()->addMonth()]);
        $bid->lines()->create(['ean' => '4948570000555', 'min_quantity' => 1, 'unit_price' => 700]);
        $this->order('processing');
        $this->assertSame(0, BidRequest::count());

        BrandTerm::where('brand', 'iiyama')->update(['bid_min_quantity' => 5]);
        $this->order('processing', iiyama: 3, id: '7002', company: 'Andere Klant');
        $this->assertSame(0, BidRequest::count());
    }

    public function test_approve_and_send_from_the_task(): void
    {
        $this->order('processing');
        $task = Task::sole();
        $this->actingAs(User::factory()->create());

        Livewire::test(ViewTask::class, ['record' => $task->getRouteKey()])
            ->callAction('send_bid_request', ['to' => 'bids@iiyama.test', 'cc' => '', 'subject' => 'Bidaanvraag', 'body' => 'Aangepaste tekst'])
            ->assertHasNoActionErrors();

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/users/bids%40voorbeeld.nl/sendMail')
            && $r['message']['toRecipients'] === [['emailAddress' => ['address' => 'bids@iiyama.test']]]
            && $r['message']['body']['content'] === 'Aangepaste tekst' && $r['saveToSentItems'] === true);
        $this->assertSame('sent', BidRequest::sole()->status);
        $this->assertSame(TaskStatus::Done, $task->fresh()->status);
    }

    public function test_a_cancelled_order_drops_the_request_or_asks_to_withdraw_it(): void
    {
        $this->order('processing');
        $this->order('cancelled');
        $this->assertSame('cancelled', BidRequest::sole()->status);
        $this->assertSame(TaskStatus::Dismissed, Task::sole()->status);

        $this->order('processing', id: '7003');
        BidRequest::where('order_number', '7003')->update(['status' => 'sent', 'sent_at' => now()]);
        $this->order('refunded', id: '7003');
        $this->assertSame('Order 7003 vervallen: bidaanvraag bij iiyama intrekken', Task::latest('id')->value('title'));
    }

    public function test_list_screen(): void
    {
        $this->order('processing');
        $this->actingAs(User::factory()->create());

        Livewire::test(ListBidRequests::class)
            ->assertSee('Gemeente Voorbeeld')
            ->assertSee('heeft alles op voorraad')
            ->callTableAction('skip_bid_request', BidRequest::sole(), ['reason' => 'Klant betaalt adviesprijs']);
        $this->assertSame('cancelled', BidRequest::sole()->status);
    }
}
