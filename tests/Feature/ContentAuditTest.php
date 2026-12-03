<?php

namespace Tests\Feature;

use App\Enrichment\ContentAudit;
use App\Filament\Resources\ContentFindings\ContentFindingResource;
use App\Filament\Resources\ContentFindings\Pages\ListContentFindings;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\WooProducts\Pages\ListWooProducts;
use App\Jobs\RunContentAudit;
use App\Models\BrandTerm;
use App\Models\ContentFinding;
use App\Models\Product;
use App\Models\ShopConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The content check: fixed rules, changes nothing, ignored findings stay ignored. Fictional texts. */
class ContentAuditTest extends TestCase
{
    use RefreshDatabase;

    private function audit(): void
    {
        (new RunContentAudit)->handle(app(ContentAudit::class), app(\App\Enrichment\SeoCheck::class));
    }

    private function product(array $attributes): Product
    {
        return Product::create($attributes + ['content_status' => 'published', 'seo_title' => 'Titel', 'seo_description' => 'Meta', 'focus_keyword' => 'Titel']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        ShopConnection::current()->update(['url' => 'https://makkelijkpresenteren.kinsta.cloud']);
        BrandTerm::create(['brand' => 'Sony', 'website_domains' => ['pro.sony']]);
        $this->product(['name' => 'Epson EB-L630U', 'brand' => 'Epson']); // so Epson is a brand the shop sells
    }

    public function test_a_competitor_brand_link_and_ai_leftover_are_found(): void
    {
        $sony = $this->product([
            'name' => 'Sony VPL-PHZ51', 'brand' => 'Sony', 'sku' => 'VPL-PHZ51',
            'description' => '<p>Net als de Epson EB-L630U is dit een laserprojector. Als AI kan ik geen prijzen noemen.</p>'
                .'<p><a href="https://www.concurrent.example/vpl-phz51">bekijk</a> <a href="https://pro.sony/vpl-phz51">Sony</a> <a href="https://makkelijkpresenteren.kinsta.cloud/x">shop</a></p>',
            'seo_title' => 'Sony VPL-PHZ51 laserprojector met een veel te lange titel van meer dan zestig tekens',
            'focus_keyword' => 'VPL-PHZ51',
        ]);

        $this->audit();

        $found = ContentFinding::where('product_id', $sony->id)->get()->map(fn ($f) => $f->type.': '.$f->detail)->all();
        $this->assertContains('other_brand: Noemt Epson', $found);
        $this->assertContains('leftover: Bevat "als ai"', $found);
        $this->assertContains('foreign_link: Link naar concurrent.example', $found);
        $this->assertNotContains('foreign_link: Link naar pro.sony', $found);
        $this->assertNotContains('foreign_link: Link naar makkelijkpresenteren.kinsta.cloud', $found);
        $this->assertTrue(collect($found)->contains(fn ($f) => str_starts_with($f, 'seo_length')));

        // The check itself changes nothing.
        $this->assertStringContainsString('Epson', $sony->fresh()->description);
    }

    public function test_ignored_findings_stay_ignored_and_fixed_ones_disappear(): void
    {
        $text = '<p>Beugel voor schermen van Epson en andere merken, tot 50 kg en VESA 600x400.</p>';
        $mount = $this->product(['name' => 'Vogel\'s beugel', 'brand' => "Vogel's", 'description' => $text]);
        $this->audit();

        $finding = ContentFinding::where('product_id', $mount->id)->where('type', 'other_brand')->sole();
        $finding->update(['ignored_at' => now()]);
        $this->audit();
        $this->assertNotNull($finding->fresh()->ignored_at);

        $mount->update(['description' => '<p>Beugel tot 50 kg en VESA 600x400.</p>']);
        $this->audit();
        $this->assertSame(0, ContentFinding::where('product_id', $mount->id)->where('type', 'other_brand')->count());
    }

    public function test_duplicate_texts_are_found(): void
    {
        $text = '<p>'.str_repeat('Een professioneel scherm met hoge helderheid voor dagelijks gebruik. ', 3).'</p>';
        $a = $this->product(['name' => 'Scherm A', 'brand' => 'Epson', 'description' => $text]);
        $b = $this->product(['name' => 'Scherm B', 'brand' => 'Epson', 'description' => $text]);

        $this->audit();

        $this->assertSame("Zelfde omschrijving als product #{$b->id}", ContentFinding::where('product_id', $a->id)->where('type', 'duplicate')->value('detail'));
    }

    public function test_screen_shows_high_findings_first_and_can_ignore(): void
    {
        $this->product(['name' => 'Sony X', 'brand' => 'Sony', 'description' => '<p><a href="https://concurrent.example">x</a></p>']);
        $this->audit();
        $this->actingAs(User::factory()->create());

        $this->get(ContentFindingResource::getUrl())->assertOk()->assertSee('Link naar concurrent.example');

        $finding = ContentFinding::where('type', 'foreign_link')->sole();
        Livewire::test(ListContentFindings::class)->callTableAction('ignore', $finding);
        $this->assertNotNull($finding->fresh()->ignored_at);
    }

    public function test_the_other_filters_work(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ListProducts::class)->filterTable('in_shop', true)->assertSuccessful();
        Livewire::test(ListWooProducts::class)->filterTable('with_supplier', true)->assertSuccessful();
        Livewire::test(ListContentFindings::class)->filterTable('ignored', true)->assertSuccessful();
    }
}
