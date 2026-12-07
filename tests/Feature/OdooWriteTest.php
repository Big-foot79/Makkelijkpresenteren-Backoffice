<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Filament\Resources\OdooExports\Pages\EditOdooExport;
use App\Filament\Resources\OdooExports\Pages\ListOdooExports;
use App\Filament\Resources\SupplierItems\Pages\ListSupplierItems;
use App\Jobs\ApplyOdooNames;
use App\Jobs\SetOdooBarcodes;
use App\Jobs\WriteToOdoo;
use App\Models\BrandTerm;
use App\Models\JobRun;
use App\Models\OdooCategory;
use App\Models\OdooExport;
use App\Models\OdooTemplate;
use App\Models\OdooVariant;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\Task;
use App\Models\User;
use App\Odoo\OdooBarcodeProposals;
use App\Odoo\OdooClient;
use App\Odoo\OdooLookup;
use App\Odoo\OdooPriceCheck;
use App\Odoo\OdooProposal;
use App\Odoo\OdooReport;
use App\Odoo\OdooSeries;
use App\Odoo\OdooWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeOdoo;
use Tests\TestCase;

/** Phase 7e: "Naar Odoo" proposals and writing them (trial and real) against a fake Odoo. Fictional data. */
class OdooWriteTest extends TestCase
{
    use RefreshDatabase;

    private FakeOdoo $odoo;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::write('odoo.url', 'https://odoo.example.test');
        Setting::write('odoo.api_key', 'test-key', true);
        Setting::write('odoo.company_id', '1');
        OdooCategory::create(['odoo_id' => 42, 'name' => 'Video / Signage / Display']);
        $this->odoo = (new FakeOdoo)->fake();
        $this->supplier = Supplier::create(['name' => 'Distri', 'code' => 'distri', 'is_active' => true]);
    }

    private function item(string $ean, string $mpn, float $net, ?float $msrp = null): SupplierItem
    {
        return SupplierItem::create(['supplier_id' => $this->supplier->id, 'sku' => 'D-'.$mpn, 'ean' => $ean, 'mpn' => $mpn, 'brand' => 'Voorbeeld', 'net_price' => $net, 'msrp' => $msrp, 'is_listed' => true]);
    }

    private function write(OdooExport $export, bool $trial): string
    {
        return JobRun::track('odoo.write', 'test', fn (JobRun $run) => OdooWriter::run($run, [$export->fresh()], $trial));
    }

    public function test_a_proposal_uses_the_advice_price_or_cost_plus_thirty_percent(): void
    {
        $withAdvice = app(OdooProposal::class)->forSupplierItem($this->item('4900000000028', 'VB-10', 100, 150));
        $this->assertEquals(100, $withAdvice->cost_price);
        $this->assertEquals(150, $withAdvice->sales_price);
        $this->assertSame('Adviesprijs', $withAdvice->price_source);

        $without = app(OdooProposal::class)->forSupplierItem($this->item('4900000000035', 'VB-20', 200));
        $this->assertEquals(260, $without->sales_price);
        $this->assertSame('Kostprijs + 30%', $without->price_source);
        $this->assertSame('Voorbeeld - VB-20 -', $without->templateName());
        $this->assertSame('draft', $without->status, 'no category yet');
        $this->assertSame(['categorie'], $without->missing());
    }

    public function test_trial_run_writes_nothing(): void
    {
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000035', 'VB-20', 200));
        $export->update(['odoo_category_id' => 42, 'extra' => 'Muurbeugel', 'status' => 'ready']);

        $summary = $this->write($export, trial: true);

        $this->assertSame('Proefrun: 1 gelukt, 0 niet', $summary);
        $this->assertSame([], $this->odoo->writes());
        $this->assertStringContainsString('zou aanmaken: nieuw product "Voorbeeld - VB-20 - Muurbeugel -"', $export->fresh()->message);
        $this->assertSame('ready', $export->fresh()->status);
    }

    public function test_real_write_needs_the_switch(): void
    {
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000035', 'VB-20', 200));
        $export->update(['odoo_category_id' => 42, 'status' => 'ready']);

        $this->write($export, trial: false);

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertStringContainsString('Schrijven naar Odoo staat uit', $export->fresh()->message);
        $this->assertSame([], $this->odoo->writes());
    }

    public function test_a_new_single_product(): void
    {
        Setting::write('odoo.write', '1');
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000035', 'VB-20', 200));
        $export->update(['odoo_category_id' => 42, 'extra' => 'Muurbeugel', 'status' => 'ready']);

        $this->write($export, trial: false);

        $export->refresh();
        $this->assertSame('done', $export->status, (string) $export->message);
        $template = collect($this->odoo->db['product.template'])->firstWhere('name', 'Voorbeeld - VB-20 - Muurbeugel -');
        $this->assertEquals(260, $template['list_price']);
        $this->assertSame(42, $template['categ_id']);
        $this->assertSame([[6, 0, [86]]], $template['product_tag_ids'], 'existing brand tag reused');
        $variant = $this->odoo->db['product.product'][$export->odoo_variant_id];
        $this->assertSame('4900000000035', $variant['barcode']);
        $this->assertEquals(200, $variant['standard_price']);
    }

    public function test_a_new_variant_in_an_existing_series_like_the_bz35l(): void
    {
        Setting::write('odoo.write', '1');
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000042', '65VX35', 900, 1300));
        $export->update(['odoo_template_id' => 617, 'status' => 'ready']);
        $this->assertSame('variant', $export->plannedAction());

        $this->write($export, trial: false);

        $export->refresh();
        $this->assertSame('done', $export->status, (string) $export->message);
        $this->assertContains($export->model, array_column($this->odoo->db['product.attribute.value'], 'name'));
        $variant = $this->odoo->db['product.product'][$export->odoo_variant_id];
        $this->assertSame(617, $variant['product_tmpl_id']);
        $this->assertSame('4900000000042', $variant['barcode']);
        $ptav = $this->odoo->db['product.template.attribute.value'][$variant['product_template_attribute_value_ids'][0]];
        $this->assertEquals(1300, $ptav['price_extra'], 'series price 0 + extra');
        // The existing variant is untouched.
        $this->assertSame('4900000000011', $this->odoo->db['product.product'][6736]['barcode']);
    }

    public function test_a_new_series_gets_the_uitvoering_attribute_and_tags(): void
    {
        Setting::write('odoo.write', '1');
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000059', '43ZX10', 400, 600));
        $export->update(['series' => 'ZX10 Series', 'odoo_category_id' => 42, 'status' => 'ready']);

        $this->write($export, trial: false);

        $export->refresh();
        $this->assertSame('done', $export->status, (string) $export->message);
        $template = collect($this->odoo->db['product.template'])->firstWhere('name', 'Voorbeeld - ZX10 Series -');
        $this->assertEquals(0, $template['list_price']);
        $this->assertContains('ZX10', array_column($this->odoo->db['product.tag'], 'name'));
        $this->assertSame('Voorbeeld - ZX10 Series - (43ZX10)', $export->displayName());
    }

    public function test_refuses_to_add_an_attribute_to_a_product_without_series(): void
    {
        Setting::write('odoo.write', '1');
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000066', 'X-1', 50));
        $export->update(['odoo_template_id' => 700, 'status' => 'ready']);

        $this->write($export, trial: false);

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertStringContainsString('nog geen serie', $export->fresh()->message);
        $this->assertSame([], $this->odoo->writes());
    }

    public function test_an_existing_product_only_gets_its_prices(): void
    {
        Setting::write('odoo.write', '1');
        OdooVariant::create(['odoo_id' => 6736, 'odoo_template_id' => 617, 'name' => 'x', 'barcode' => '4900000000011']);
        $product = Product::create(['name' => 'Voorbeeld 85VX35', 'brand' => 'Voorbeeld', 'ean' => '4900000000011', 'sku' => '85VX35']);
        $this->item('4900000000011', '85BZ35P', 3000, 3760);

        $export = app(OdooProposal::class)->forProduct($product);
        $this->assertSame('prices', $export->plannedAction());
        $this->assertSame('ready', $export->status, 'no category needed for prices');

        $this->write($export, trial: false);

        $this->assertSame('done', $export->fresh()->status, (string) $export->fresh()->message);
        $this->assertEquals(3000, $this->odoo->db['product.product'][6736]['standard_price']);
        $this->assertEquals(3760, $this->odoo->db['product.template.attribute.value'][485]['price_extra']);
        $this->assertCount(2, $this->odoo->writes(), 'only cost and price');
    }

    public function test_screens(): void
    {
        Queue::fake();
        $this->actingAs($admin = User::factory()->create());
        $item = $this->item('4900000000035', 'VB-20', 200);

        Livewire::test(ListSupplierItems::class)->callTableBulkAction('to_odoo', [$item]);
        $export = OdooExport::sole();

        Livewire::test(EditOdooExport::class, ['record' => $export->getRouteKey()])
            ->assertSee('Nieuw product: Voorbeeld - VB-20 -')
            ->fillForm(['odoo_category_id' => 42, 'extra' => 'Muurbeugel'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('ready', $export->fresh()->status);

        Livewire::test(ListOdooExports::class)
            ->assertTableBulkActionHidden('write')
            ->callTableBulkAction('trial', [$export]);
        Queue::assertPushed(WriteToOdoo::class, fn ($job) => $job->trial === true);

        Setting::write('odoo.write', '1');
        Livewire::test(ListOdooExports::class)->assertTableBulkActionVisible('write');
    }

    public function test_cost_out_of_date_and_changed_by_hand(): void
    {
        $product = Product::create(['name' => 'Voorbeeld 85VX35', 'brand' => 'Voorbeeld', 'ean' => '4900000000011']);
        $this->item('4900000000011', '85VX35', 3000);
        OdooTemplate::create(['odoo_id' => 617, 'name' => 'Voorbeeld - VX35 Series -']);
        $variant = OdooVariant::create(['odoo_id' => 6736, 'odoo_template_id' => 617, 'name' => 'x', 'barcode' => '4900000000011', 'product_id' => $product->id, 'cost_price' => 2500, 'sales_price' => 3760]);

        app(OdooPriceCheck::class)->run();
        $this->assertTrue($variant->fresh()->cost_differs);
        $this->assertEquals(3000, $variant->fresh()->expected_cost);

        // The backoffice wrote 3000 / 3760; later someone sets the sales price by hand in Odoo.
        OdooExport::create(['ean' => '4900000000011', 'status' => 'done', 'odoo_variant_id' => 6736, 'cost_price' => 3000, 'sales_price' => 3760, 'written_at' => now()]);
        $variant->update(['cost_price' => 3000, 'sales_price' => 3500]);

        app(OdooPriceCheck::class)->run();
        $this->assertFalse($variant->fresh()->cost_differs);
        $this->assertSame('verkoopprijs € 3500.00 (backoffice schreef € 3760.00)', $variant->fresh()->changed_by_hand);
        $task = Task::where('data->type', 'odoo_changed')->sole();
        $this->assertSame('Odoo: 1 producten met de hand gewijzigd', $task->title);

        // Back as written: the task closes.
        $variant->update(['sales_price' => 3760]);
        app(OdooPriceCheck::class)->run();
        $this->assertSame(TaskStatus::Done, $task->fresh()->status);
    }

    public function test_an_existing_product_keeps_its_odoo_price_without_advice_price(): void
    {
        OdooVariant::create(['odoo_id' => 800, 'odoo_template_id' => 700, 'name' => 'x', 'barcode' => '4900000000073', 'sales_price' => 180]);
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000073', 'L-1', 100));
        $this->assertEquals(180, $export->sales_price);
        $this->assertSame('Huidige prijs in Odoo', $export->price_source);

        // Below cost + 30%: then cost x 1.3.
        OdooVariant::where('odoo_id', 800)->update(['sales_price' => 110]);
        $export = app(OdooProposal::class)->forSupplierItem(SupplierItem::where('ean', '4900000000073')->sole());
        $this->assertEquals(130, $export->sales_price);
    }

    public function test_applying_name_proposals(): void
    {
        $t = OdooTemplate::create(['odoo_id' => 700, 'name' => '4900000000080', 'proposed_name' => 'Voorbeeld - L-2 -']);

        (new ApplyOdooNames([$t->id], trial: true))->handle();
        $this->assertSame([], $this->odoo->writes());
        $this->assertSame('4900000000080', $t->fresh()->name);

        Setting::write('odoo.write', '1');
        (new ApplyOdooNames([$t->id], trial: false))->handle();
        $this->assertSame('Voorbeeld - L-2 -', $this->odoo->db['product.template'][700]['name']);
        $this->assertSame('Voorbeeld - L-2 -', $t->fresh()->name);
        $this->assertNull($t->fresh()->proposed_name);
    }

    public function test_a_single_product_becomes_a_series_and_keeps_its_variant(): void
    {
        $this->assertSame('TE15A-B2AG Series', OdooSeries::seriesFromModel('TE8615A-B2AG'));
        $this->odoo->db['product.template'][700]['attribute_line_ids'] = [];
        $this->odoo->db['product.template'][700]['product_variant_ids'] = [800];
        $this->odoo->db['product.product'][800]['active'] = true;
        $this->odoo->db['product.product'][800]['barcode'] = '4900000000097';

        $trial = (new OdooSeries(OdooClient::make()))->convert(700, 'Voorbeeld - TE15A Series -', 'TE8615A', trial: true);
        $this->assertStringStartsWith('Proefrun:', $trial);
        $this->assertSame([], $this->odoo->writes());

        Setting::write('odoo.write', '1');
        (new OdooSeries(OdooClient::make()))->convert(700, 'Voorbeeld - TE15A Series -', 'TE8615A', trial: false);

        $variant = $this->odoo->db['product.product'][800];
        $this->assertSame('4900000000097', $variant['barcode'], 'same product, same barcode');
        $this->assertCount(1, $variant['product_template_attribute_value_ids']);
        $this->assertEquals(100, $this->odoo->db['product.template.attribute.value'][$variant['product_template_attribute_value_ids'][0]]['price_extra']);
        $this->assertEquals(0, $this->odoo->db['product.template'][700]['list_price']);
        $this->assertSame('Voorbeeld - TE15A Series -', $this->odoo->db['product.template'][700]['name']);
        $this->assertCount(1, array_filter($this->odoo->db['product.product'], fn ($v) => $v['product_tmpl_id'] === 700), 'no extra product');

        // Now the other sizes can be added as variants of this series.
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000103', 'TE7515A', 900, 1300));
        $export->update(['odoo_template_id' => 700, 'status' => 'ready']);
        $this->write($export, trial: false);
        $this->assertSame('done', $export->fresh()->status, (string) $export->fresh()->message);
    }

    /** A series like the LH60: attribute "size", template priced on the 32", the 55" as a difference. */
    private function sizeSeries(): void
    {
        $db = &$this->odoo->db;
        $db['product.attribute'][7] = ['id' => 7, 'name' => 'size'];
        $db['product.attribute.value'][50] = ['id' => 50, 'attribute_id' => 7, 'name' => '32 inch'];
        $db['product.attribute.value'][51] = ['id' => 51, 'attribute_id' => 7, 'name' => '55 inch'];
        $db['product.template'][725] = ['id' => 725, 'name' => 'Voorbeeld - LX60 Series -', 'list_price' => 325.62, 'attribute_line_ids' => [205]];
        $db['product.template.attribute.line'][205] = ['id' => 205, 'product_tmpl_id' => 725, 'attribute_id' => 7, 'value_ids' => [50, 51]];
        $db['product.template.attribute.value'][680] = ['id' => 680, 'product_tmpl_id' => 725, 'product_attribute_value_id' => 50, 'price_extra' => 0.0, 'name' => '32 inch'];
        $db['product.template.attribute.value'][679] = ['id' => 679, 'product_tmpl_id' => 725, 'product_attribute_value_id' => 51, 'price_extra' => 289.26, 'name' => '55 inch'];
        $db['product.product'][7496] = ['id' => 7496, 'product_tmpl_id' => 725, 'barcode' => '4900000000110', 'standard_price' => 0.0, 'product_template_attribute_value_ids' => [680]];
        $db['product.product'][7495] = ['id' => 7495, 'product_tmpl_id' => 725, 'barcode' => '4900000000127', 'standard_price' => 0.0, 'product_template_attribute_value_ids' => [679]];
    }

    public function test_series_price_to_zero_keeps_every_variant_price(): void
    {
        $this->sizeSeries();
        $series = new OdooSeries(OdooClient::make());

        $this->assertStringContainsString('55 inch: 325.62 + 289.26 = 614.88', $series->zeroBasePrice(725, trial: true));
        $this->assertSame([], $this->odoo->writes());

        Setting::write('odoo.write', '1');
        $series->zeroBasePrice(725, trial: false);

        $this->assertEquals(0, $this->odoo->db['product.template'][725]['list_price']);
        $this->assertEquals(325.62, $this->odoo->db['product.template.attribute.value'][680]['price_extra']);
        $this->assertEquals(614.88, $this->odoo->db['product.template.attribute.value'][679]['price_extra']);
    }

    public function test_a_variant_in_a_series_with_its_own_attribute_and_base_price(): void
    {
        $this->sizeSeries();
        Setting::write('odoo.write', '1');

        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000134', 'LX4360', 400, 499));
        $export->update(['odoo_template_id' => 725, 'model' => '43 inch', 'status' => 'ready']);
        $this->write($export, trial: false);

        $export->refresh();
        $this->assertSame('done', $export->status, (string) $export->message);
        $value = collect($this->odoo->db['product.attribute.value'])->firstWhere('name', '43 inch');
        $this->assertSame(7, $value['attribute_id'], 'the series keeps its own attribute "size"');
        $variant = $this->odoo->db['product.product'][$export->odoo_variant_id];
        $ptav = $this->odoo->db['product.template.attribute.value'][$variant['product_template_attribute_value_ids'][0]];
        $this->assertEquals(499 - 325.62, $ptav['price_extra'], 'on top of the series price, so the variant costs 499');
    }

    public function test_odoo_only_products_are_checked_against_the_distributors(): void
    {
        // Not in the shop, only at a distributor (like Audiobizz for AUDAC): its price list is the reference.
        $this->item('4900000000141', 'NX204', 317.47, 510);
        OdooTemplate::create(['odoo_id' => 900, 'name' => 'Voorbeeld - NX series -']);
        $same = OdooVariant::create(['odoo_id' => 9001, 'odoo_template_id' => 900, 'name' => 'NX204', 'barcode' => '4900000000141', 'cost_price' => 317.47]);
        $this->item('4900000000158', 'NX222', 400);
        $old = OdooVariant::create(['odoo_id' => 9002, 'odoo_template_id' => 900, 'name' => 'NX222', 'barcode' => '4900000000158', 'cost_price' => 373.50]);
        $nowhere = OdooVariant::create(['odoo_id' => 9003, 'odoo_template_id' => 900, 'name' => 'NX240', 'barcode' => '4900000000165', 'cost_price' => 404.63]);

        $summary = app(OdooPriceCheck::class)->run();

        $this->assertStringContainsString('2 varianten bij een leverancier, 0 herkend op modelnummer in een prijslijst, kostprijs wijkt af: 1', $summary);
        $this->assertSame('Distri', $same->fresh()->suppliers);
        $this->assertFalse($same->fresh()->cost_differs);
        $this->assertTrue($old->fresh()->cost_differs);
        $this->assertEquals(400, $old->fresh()->expected_cost);
        $this->assertNull($nowhere->fresh()->suppliers);
        $this->assertFalse($nowhere->fresh()->cost_differs);
    }

    public function test_products_without_barcode_are_recognised_on_model_number_in_a_brand_list(): void
    {
        $list = PriceList::create(['name' => 'Voorbeeld lijstprijzen', 'brand' => 'Voorbeeld', 'file_path' => 'x.xlsx', 'status' => 'imported']);
        $list->items()->createMany([
            ['mpn' => 'CX-Z 2K4', 'msrp' => 3120],
            ['mpn' => 'PL-DX24-BK', 'msrp' => 830],
            ['mpn' => 'PL-DX24-YM-BK', 'msrp' => 104],
            ['mpn' => 'AD-C4T-ZB-WH', 'msrp' => 192],
        ]);
        BrandTerm::create(['brand' => 'Voorbeeld', 'discount_percent' => 37]);

        $make = function (int $id, string $template, string $value, float $price, float $cost = 0) {
            OdooTemplate::firstOrCreate(['odoo_id' => $id], ['name' => $template]);

            return OdooVariant::create(['odoo_id' => $id * 10 + random_int(0, 9), 'odoo_template_id' => $id, 'name' => "{$template} ({$value})", 'sales_price' => $price, 'cost_price' => $cost]);
        };
        $amp = $make(1, 'Voorbeeld - CX-Z Series Amplifiers -', '2K4', 3121, 1966.23);
        $speaker = $make(2, 'Voorbeeld - Performance Serie -', 'PL-DX24, Zwart', 830);
        $mount = $make(3, 'Voorbeeld - Performance Serie DC - Yoke Mount -', 'PL-DX24, Zwart', 104);
        $ceiling = $make(4, 'Voorbeeld - AD-C Series -', 'C4T-ZB', 193);
        $other = $make(5, 'Voorbeeld - Losse Beugel -', 'PL-DX24, Zwart', 177); // a mount without its own list row

        app(OdooPriceCheck::class)->run();

        $this->assertSame('CX-Z 2K4', $amp->fresh()->list_model);
        $this->assertEquals(1965.60, $amp->fresh()->expected_cost, '3120 minus 37%');
        $this->assertFalse($amp->fresh()->cost_differs);
        $this->assertSame('PL-DX24-BK', $speaker->fresh()->list_model);
        $this->assertTrue($speaker->fresh()->cost_differs, 'cost 0 in Odoo');
        $this->assertSame('PL-DX24-YM-BK', $mount->fresh()->list_model, 'Yoke Mount is -YM');
        $this->assertSame('AD-C4T-ZB-WH', $ceiling->fresh()->list_model, 'only exists in white');
        $this->assertNull($other->fresh()->list_model, 'price too far from the speaker: another product');
        $this->assertSame('Prijslijst Voorbeeld', $speaker->fresh()->suppliers);

        // Prices to Odoo by variant id (there is no barcode).
        Setting::write('odoo.write', '1');
        $this->odoo->db['product.product'][$speaker->odoo_id] = ['id' => $speaker->odoo_id, 'product_tmpl_id' => 700, 'barcode' => false, 'standard_price' => 0.0, 'product_template_attribute_value_ids' => []];
        $export = app(OdooProposal::class)->forOdooVariant($speaker->fresh());
        $this->assertSame('prices', $export->plannedAction());
        $this->assertEquals(522.90, $export->cost_price);
        $this->assertEquals(830, $export->sales_price);

        $this->write($export, trial: false);
        $this->assertSame('done', $export->fresh()->status, (string) $export->fresh()->message);
        $this->assertEquals(522.90, $this->odoo->db['product.product'][$speaker->odoo_id]['standard_price']);
        $this->assertEquals(830, $this->odoo->db['product.template'][700]['list_price']);
    }

    public function test_a_product_in_odoo_twice_is_flagged_and_prices_go_to_the_chosen_variant(): void
    {
        Setting::write('odoo.write', '1');
        // The shop knows the 75" under EAN ...011; the distributor (and the series in Odoo) under ...172.
        $product = Product::create(['name' => 'Voorbeeld 75VX30', 'brand' => 'Voorbeeld', 'ean' => '4900000000011', 'supplier_eans' => ['4900000000172']]);
        $this->item('4900000000011', '75VX30', 892.47, 2090);
        OdooTemplate::create(['odoo_id' => 617, 'name' => 'Voorbeeld - VX35 Series -']);
        OdooTemplate::create(['odoo_id' => 700, 'name' => 'Los - Product -']);
        $series = OdooVariant::create(['odoo_id' => 6736, 'odoo_template_id' => 617, 'name' => 'Voorbeeld - VX35 Series - (75 inch)', 'barcode' => '4900000000172', 'product_id' => $product->id, 'matched_by' => 'supplier_ean', 'cost_price' => 1174.79]);
        $loose = OdooVariant::create(['odoo_id' => 800, 'odoo_template_id' => 700, 'name' => 'Los - Product -', 'barcode' => '4900000000011', 'product_id' => $product->id, 'matched_by' => 'ean']);
        $this->odoo->db['product.product'][6736]['barcode'] = '4900000000172';
        $this->odoo->db['product.product'][800]['barcode'] = '4900000000011';

        app(OdooReport::class)->evaluate();
        $this->assertContains('duplicate_product', OdooTemplate::where('odoo_id', 617)->sole()->findings);
        $this->assertContains('duplicate_product', OdooTemplate::where('odoo_id', 700)->sole()->findings);

        // Without choosing: not written, with the reason.
        $unpinned = app(OdooProposal::class)->forProduct($product);
        $this->assertSame('draft', $unpinned->status);
        $this->assertStringContainsString('Staat 2 keer in Odoo', $unpinned->message);

        // Chosen in the Odoo report: exactly that variant in the series gets the price.
        $export = app(OdooProposal::class)->forProduct($product, null, $series);
        $this->assertSame('ready', $export->status);
        $this->write($export, trial: false);

        $this->assertSame('done', $export->fresh()->status, (string) $export->fresh()->message);
        $this->assertEquals(892.47, $this->odoo->db['product.product'][6736]['standard_price']);
        $this->assertEquals(0, $this->odoo->db['product.product'][800]['standard_price'], 'the loose duplicate is left alone');
    }

    public function test_a_price_that_could_not_be_written_is_not_seen_as_changed_by_hand(): void
    {
        Setting::write('odoo.write', '1');
        // A variant with two attributes (model and colour): only the cost price can be written.
        $this->odoo->db['product.product'][6736]['product_template_attribute_value_ids'] = [485, 486];
        $this->odoo->db['product.template.attribute.value'][486] = ['id' => 486, 'product_tmpl_id' => 617, 'product_attribute_value_id' => 999, 'price_extra' => 0.0];
        OdooVariant::create(['odoo_id' => 6736, 'odoo_template_id' => 617, 'name' => 'x', 'barcode' => '4900000000011', 'cost_price' => 0, 'sales_price' => 3000]);
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000011', 'VX-1', 2000, 3200));

        $this->write($export, trial: false);

        $this->assertNull($export->fresh()->sales_price);
        OdooVariant::where('odoo_id', 6736)->update(['cost_price' => 2000]);
        app(OdooPriceCheck::class)->changedByHand();
        $this->assertNull(OdooVariant::where('odoo_id', 6736)->value('changed_by_hand'));
    }

    public function test_an_article_perhaps_already_in_odoo_without_barcode_waits_for_a_choice(): void
    {
        Setting::write('odoo.write', '1');
        OdooTemplate::create(['odoo_id' => 700, 'name' => 'Voorbeeld - SUB118 -']);
        OdooVariant::create(['odoo_id' => 800, 'odoo_template_id' => 700, 'name' => 'Voorbeeld - SUB118 - (OB)', 'barcode' => null, 'cost_price' => 0]);
        OdooTemplate::create(['odoo_id' => 701, 'name' => 'Voorbeeld - SUB112/OB -']);
        OdooVariant::create(['odoo_id' => 801, 'odoo_template_id' => 701, 'name' => 'Voorbeeld - SUB112/OB -', 'barcode' => '4900000000196']);

        $item = $this->item('4900000000189', 'SUB118/B', 1007.79, 1619);
        $this->assertSame('mogelijk', OdooLookup::status($item->ean, $item->brand, $item->mpn));
        $this->assertSame('ja', OdooLookup::status('4900000000196', 'Voorbeeld', 'SUB112/OB'));
        $this->assertNull(OdooLookup::status('4900000000202', 'Voorbeeld', 'SUB112/B'), 'the /OB with its own barcode is another product');

        $export = app(OdooProposal::class)->forSupplierItem($item);
        $export->update(['odoo_category_id' => 42]);
        $this->assertSame('draft', $export->fresh()->status);
        $this->assertStringContainsString('Mogelijk al in Odoo', $export->message);
        $this->assertContains('keuze: bestaand product in Odoo of toch nieuw', $export->fresh()->missing());

        // "Yes, that is this one": only prices, and the Odoo product gets the barcode.
        $this->actingAs(User::factory()->create());
        Livewire::test(EditOdooExport::class, ['record' => $export->getRouteKey()])
            ->fillForm(['odoo_variant_id' => 800])
            ->call('save')
            ->assertHasNoFormErrors();
        $export->refresh();
        $this->assertSame('ready', $export->status);
        $this->assertSame('prices', $export->plannedAction());

        $this->write($export, trial: false);
        $this->assertSame('done', $export->fresh()->status, (string) $export->fresh()->message);
        $this->assertSame('4900000000189', $this->odoo->db['product.product'][800]['barcode']);
        $this->assertEquals(1007.79, $this->odoo->db['product.product'][800]['standard_price']);
        $this->assertCount(2, $this->odoo->db['product.template'], 'no new product');
    }

    public function test_new_anyway_after_checking(): void
    {
        OdooTemplate::create(['odoo_id' => 700, 'name' => 'Voorbeeld - SUB118 -']);
        OdooVariant::create(['odoo_id' => 800, 'odoo_template_id' => 700, 'name' => 'Voorbeeld - SUB118 - (OB)', 'barcode' => null]);
        $export = app(OdooProposal::class)->forSupplierItem($this->item('4900000000189', 'SUB118/B', 1007.79, 1619));

        $this->actingAs(User::factory()->create());
        Livewire::test(EditOdooExport::class, ['record' => $export->getRouteKey()])
            ->fillForm(['confirmed_new' => true, 'odoo_category_id' => 42])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('ready', $export->fresh()->status);
        $this->assertSame('new', $export->fresh()->plannedAction());
    }

    public function test_barcodes_are_proposed_for_odoo_variants_without_one(): void
    {
        $this->item('4900000000219', 'SUB118/OB', 1243.09, 1997);
        $this->item('4900000000226', 'SUB118/B', 1007.79, 1619);
        $this->item('4900000000233', 'NW222/B', 527.55, 847);
        $this->item('4900000000240', 'AMB-1', 100, 160);
        SupplierItem::create(['supplier_id' => Supplier::create(['name' => 'Distri 2', 'code' => 'distri2', 'is_active' => true])->id, 'sku' => 'X-AMB-1', 'ean' => '4900000000257', 'mpn' => 'AMB-1', 'brand' => 'Voorbeeld', 'net_price' => 100, 'msrp' => 160, 'is_listed' => true]); // two EANs for one model: not sure
        $this->item('4900000000011', 'TAKEN-1', 100, 160);          // EAN already on another Odoo product
        $this->item('4900000000264', 'CHEAP-1', 100, 900);          // price far from Odoo's: another product

        OdooTemplate::create(['odoo_id' => 1, 'name' => 'Voorbeeld - SUB118 -']);
        OdooTemplate::create(['odoo_id' => 2, 'name' => 'Voorbeeld - Wandpaneel']);
        OdooTemplate::create(['odoo_id' => 3, 'name' => 'Voorbeeld - Overig -']);
        $mk = fn ($id, $t, $name, $price = 0) => OdooVariant::create(['odoo_id' => $id, 'odoo_template_id' => $t, 'name' => $name, 'sales_price' => $price]);
        $ob = $mk(11, 1, 'Voorbeeld - SUB118 - (OB)', 1997);
        $normal = $mk(12, 1, 'Voorbeeld - SUB118 - (Normaal)', 1619);
        $panel = $mk(21, 2, 'Voorbeeld - Wandpaneel (NW222, Zwart)', 847);
        $amb = $mk(31, 3, 'Voorbeeld - Overig - (AMB-1)');
        $taken = $mk(32, 3, 'Voorbeeld - Overig - (TAKEN-1)');
        $cheap = $mk(33, 3, 'Voorbeeld - Overig - (CHEAP-1)', 150);
        OdooVariant::create(['odoo_id' => 6736, 'odoo_template_id' => 617, 'name' => 'x', 'barcode' => '4900000000011']);

        $this->assertSame(2, app(OdooBarcodeProposals::class)->run());

        $this->assertSame('4900000000219', $ob->fresh()->proposed_barcode);
        $this->assertSame('Distri: SUB118/OB', $ob->fresh()->proposed_barcode_from);
        $this->assertNull($normal->fresh()->proposed_barcode, '"Normaal" is not a model number');
        $this->assertSame('4900000000233', $panel->fresh()->proposed_barcode, 'Zwart = /B');
        $this->assertNull($amb->fresh()->proposed_barcode);
        $this->assertNull($taken->fresh()->proposed_barcode);
        $this->assertNull($cheap->fresh()->proposed_barcode);

        // Writing: trial writes nothing; for real it checks Odoo first and sets the barcode.
        $this->odoo->db['product.product'][11] = ['id' => 11, 'product_tmpl_id' => 700, 'barcode' => false, 'standard_price' => 0.0, 'product_template_attribute_value_ids' => []];
        $this->odoo->db['product.product'][21] = ['id' => 21, 'product_tmpl_id' => 700, 'barcode' => false, 'standard_price' => 0.0, 'product_template_attribute_value_ids' => []];
        $this->odoo->db['product.product'][999] = ['id' => 999, 'product_tmpl_id' => 700, 'barcode' => '4900000000233', 'standard_price' => 0.0, 'product_template_attribute_value_ids' => []]; // someone set it meanwhile

        (new SetOdooBarcodes([1, 2], trial: true))->handle();
        $this->assertSame([], $this->odoo->writes());

        Setting::write('odoo.write', '1');
        Queue::fake();
        (new SetOdooBarcodes([1, 2], trial: false))->handle();
        $this->assertSame('4900000000219', $this->odoo->db['product.product'][11]['barcode']);
        $this->assertFalse($this->odoo->db['product.product'][21]['barcode'], 'EAN already on another product in Odoo: skipped');
        $this->assertSame('4900000000219', $ob->fresh()->barcode);
    }
}
