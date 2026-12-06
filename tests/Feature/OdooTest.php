<?php

namespace Tests\Feature;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Filament\Resources\OdooTemplates\OdooTemplateResource;
use App\Filament\Resources\OdooTemplates\Pages\ListOdooTemplates;
use App\Jobs\FetchOdooProducts;
use App\Mcp\Servers\BackofficeServer;
use App\Mcp\Tools\ListOdooReport;
use App\Models\JobRun;
use App\Models\OdooCategory;
use App\Models\OdooTemplate;
use App\Models\OdooVariant;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\Task;
use App\Models\User;
use App\Odoo\OdooCatalog;
use App\Odoo\OdooClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Phase 7: reading Odoo (JSON-2 API), linking on barcode and the Odoo report. Fictional data. */
class OdooTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::write('odoo.url', 'https://odoo.example.test');
        Setting::write('odoo.api_key', 'test-key', true);
        Setting::write('odoo.company_id', '1');
    }

    private function fakeOdoo(): void
    {
        $templates = [
            // The house style: a series with variants.
            ['id' => 617, 'name' => 'Voorbeeld - VX35 Series -', 'categ_id' => [42, 'Video / Signage / Display'], 'product_tag_ids' => [1, 2], 'type' => 'consu', 'company_id' => [1, 'Pro-Vision AV BV'], 'create_uid' => [2, 'Martijn'], 'create_date' => '2025-03-01 10:00:00', 'write_date' => '2025-03-01 10:00:00', 'product_variant_count' => 2],
            // An EAN as name, no category, made by a colleague.
            ['id' => 858, 'name' => '8700000000017', 'categ_id' => false, 'product_tag_ids' => [], 'type' => 'consu', 'company_id' => false, 'create_uid' => [5, 'Collega'], 'create_date' => '2026-12-03 19:11:08', 'write_date' => '2026-12-03 19:12:02', 'product_variant_count' => 1],
            // Old naming, no barcode.
            ['id' => 860, 'name' => 'Beugelmerk WL40 Heavy duty wall mount', 'categ_id' => [85, 'Installatie / Kantelbare Muurbeugel'], 'product_tag_ids' => [], 'type' => 'consu', 'company_id' => [1, 'Pro-Vision AV BV'], 'create_uid' => [5, 'Collega'], 'create_date' => '2026-12-04 18:34:28', 'write_date' => '2026-12-04 18:36:23', 'product_variant_count' => 1],
            // A service: no barcode needed.
            ['id' => 900, 'name' => 'Montage - Uurtarief -', 'categ_id' => [3, 'Services'], 'product_tag_ids' => [], 'type' => 'service', 'company_id' => [1, 'Pro-Vision AV BV'], 'create_uid' => [2, 'Martijn'], 'create_date' => '2024-01-01 10:00:00', 'write_date' => '2024-01-01 10:00:00', 'product_variant_count' => 1],
        ];

        $variants = [
            ['id' => 6736, 'product_tmpl_id' => [617, 'Voorbeeld - VX35 Series -'], 'display_name' => 'Voorbeeld - VX35 Series - (55VX35)', 'barcode' => '4900000000011', 'default_code' => false, 'standard_price' => 600.0, 'lst_price' => 850.0],
            ['id' => 6737, 'product_tmpl_id' => [617, 'Voorbeeld - VX35 Series -'], 'display_name' => 'Voorbeeld - VX35 Series - (65VX35)', 'barcode' => '4900000000099', 'default_code' => false, 'standard_price' => 800.0, 'lst_price' => 1100.0],
            ['id' => 7760, 'product_tmpl_id' => [858, '8700000000017'], 'display_name' => '8700000000017', 'barcode' => '8700000000017', 'default_code' => false, 'standard_price' => 56.95, 'lst_price' => 75.93],
            ['id' => 7762, 'product_tmpl_id' => [860, 'Beugelmerk WL40 Heavy duty wall mount'], 'display_name' => 'Beugelmerk WL40 Heavy duty wall mount', 'barcode' => false, 'default_code' => false, 'standard_price' => 209.54, 'lst_price' => 349.23],
            ['id' => 7800, 'product_tmpl_id' => [900, 'Montage - Uurtarief -'], 'display_name' => 'Montage - Uurtarief -', 'barcode' => false, 'default_code' => false, 'standard_price' => 0, 'lst_price' => 75],
        ];

        Http::preventStrayRequests();
        Http::fake([
            'odoo.example.test/json/2/product.tag/search_read' => Http::response([['id' => 1, 'name' => 'VOORBEELD'], ['id' => 2, 'name' => 'VX35']]),
            'odoo.example.test/json/2/product.category/search_read' => Http::response([['id' => 42, 'complete_name' => 'Video / Signage / Display']]),
            'odoo.example.test/json/2/product.template.attribute.line/search_read' => fn (Request $r) => Http::response(($r['offset'] ?? 0) === 0 ? [['id' => 149, 'product_tmpl_id' => [617, 'x'], 'attribute_id' => [12, 'Uitvoering']]] : []),
            'odoo.example.test/json/2/product.template/search_read' => fn (Request $r) => Http::response(($r['offset'] ?? 0) === 0 ? $templates : []),
            'odoo.example.test/json/2/product.product/search_read' => fn (Request $r) => Http::response(($r['offset'] ?? 0) === 0 ? $variants : []),
            'odoo.example.test/json/2/product.template/search_count' => Http::response('4', 200, ['Content-Type' => 'application/json']),
        ]);
    }

    private function fetch(): string
    {
        return JobRun::track('odoo.fetch', 'Odoo-producten ophalen', fn (JobRun $run) => app(OdooCatalog::class)->fetch($run));
    }

    public function test_reads_odoo_with_the_json2_api_and_links_on_barcode(): void
    {
        $this->fakeOdoo();
        $own = Product::create(['name' => 'Voorbeeld 55VX35', 'brand' => 'Voorbeeld', 'ean' => '4900000000011']);
        // The 65" is known at a distributor under another EAN.
        $other = Product::create(['name' => 'Voorbeeld 65VX35', 'brand' => 'Voorbeeld', 'ean' => '4900000000028', 'supplier_eans' => ['4900000000099']]);

        $summary = $this->fetch();

        $this->assertStringContainsString('4 Odoo-producten (5 varianten): 2 gekoppeld', $summary);
        $this->assertSame($own->id, OdooVariant::where('odoo_id', 6736)->value('product_id'));
        $this->assertSame('supplier_ean', OdooVariant::where('odoo_id', 6737)->sole()->matched_by);
        $this->assertSame($other->id, OdooVariant::where('odoo_id', 6737)->value('product_id'));
        $this->assertSame(['VOORBEELD', 'VX35'], OdooTemplate::where('odoo_id', 617)->sole()->tags);
        $this->assertSame('Uitvoering', OdooTemplate::where('odoo_id', 617)->sole()->attribute);
        $this->assertSame('Video / Signage / Display', OdooCategory::where('odoo_id', 42)->value('name'));
        $this->assertNull(OdooVariant::where('odoo_id', 7762)->value('barcode'));

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'bearer test-key')
            && str_ends_with($r->url(), '/json/2/product.template/search_read')
            && $r['domain'] === [['sale_ok', '=', true], ['company_id', 'in', [1, false]]]
            && $r['context']['lang'] === 'nl_NL', 'names are read in Dutch');
        // Only reads: nothing but search_read and search_count.
        Http::assertNotSent(fn (Request $r) => ! preg_match('#/(search_read|search_count)$#', $r->url()));
    }

    public function test_the_report_finds_what_to_clean_up_with_who_made_it_and_a_proposal(): void
    {
        $this->fakeOdoo();
        $supplier = Supplier::create(['name' => 'Distri', 'code' => 'distri', 'is_active' => true]);
        SupplierItem::create(['supplier_id' => $supplier->id, 'sku' => 'D-1', 'ean' => '8700000000017', 'mpn' => 'KB-200', 'brand' => 'Kabelmerk', 'is_listed' => true]);

        $this->fetch();

        $ean = OdooTemplate::where('odoo_id', 858)->sole();
        $this->assertSame(['no_category', 'code_as_name'], $ean->findings);
        $this->assertSame('Kabelmerk - KB-200 -', $ean->proposed_name);
        $this->assertSame('Collega', $ean->created_by);

        $mount = OdooTemplate::where('odoo_id', 860)->sole();
        $this->assertSame(['naming', 'no_barcode'], $mount->findings);

        $this->assertNull(OdooTemplate::where('odoo_id', 617)->sole()->findings);
        $this->assertNull(OdooTemplate::where('odoo_id', 900)->sole()->findings, 'a service needs no barcode');

        $task = Task::where('kind', TaskKind::Other)->where('data->type', 'odoo_report')->sole();
        $this->assertSame('Odoo: 1 producten op te ruimen (1 nieuw)', $task->title, 'naming and no barcode are not in the task');

        // The next night nothing new: the task stays, without "nieuw".
        $this->fetch();
        $this->assertSame('Odoo: 1 producten op te ruimen', $task->fresh()->title);
    }

    public function test_products_gone_from_odoo_leave_the_copy(): void
    {
        $this->fakeOdoo();
        $this->fetch();
        OdooTemplate::create(['odoo_id' => 1, 'name' => 'Gearchiveerd', 'fetched_at' => now()->subDay()]);

        $this->fetch();
        $this->assertFalse(OdooTemplate::where('odoo_id', 1)->exists());
    }

    public function test_a_refused_key_gives_a_clear_message(): void
    {
        Http::fake(['odoo.example.test/*' => Http::response(['name' => 'werkzeug.exceptions.Unauthorized', 'message' => 'Invalid apikey'], 401)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Odoo weigert de API-sleutel');
        OdooClient::make()->check();
    }

    public function test_a_reminder_before_the_key_expires(): void
    {
        Setting::write('odoo.key_expires_at', today()->addDays(10)->toDateString());
        FetchOdooProducts::keyReminder();
        $this->assertStringStartsWith('Odoo-API-sleutel verloopt op', Task::where('data->type', 'odoo_key')->sole()->title);

        Setting::write('odoo.key_expires_at', today()->addMonths(3)->toDateString());
        FetchOdooProducts::keyReminder();
        $this->assertSame(TaskStatus::Done, Task::where('data->type', 'odoo_key')->sole()->status);
    }

    public function test_screens_and_connector(): void
    {
        $this->fakeOdoo();
        $this->fetch();
        $this->actingAs(User::factory()->create());

        Livewire::test(ListOdooTemplates::class)
            ->assertCanSeeTableRecords(OdooTemplate::whereNotNull('findings_since')->get())
            ->assertCanNotSeeTableRecords(OdooTemplate::where('odoo_id', 617)->get())
            ->callAction('test')
            ->assertNotified('Verbinding met Odoo gelukt');

        $this->get(OdooTemplateResource::getUrl('view', ['record' => OdooTemplate::where('odoo_id', 617)->value('id')]))
            ->assertOk()->assertSee('Voorbeeld - VX35 Series - (55VX35)');

        $agent = User::factory()->create(['role' => UserRole::Agent]);
        BackofficeServer::actingAs($agent)->tool(ListOdooReport::class, [])->assertOk()->assertSee('to_clean_up');
        BackofficeServer::actingAs($agent)->tool(ListOdooReport::class, ['finding' => 'code_as_name'])->assertOk()->assertSee('8700000000017')->assertDontSee('VX35 Series');
    }
}
