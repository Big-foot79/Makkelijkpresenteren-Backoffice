<?php

namespace Tests\Feature;

use App\Filament\Resources\SeoRestoreItems\Pages\ListSeoRestoreItems;
use App\Filament\Resources\SeoRestoreItems\SeoRestoreItemResource;
use App\Jobs\RestoreSeo;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\SeoRestoreItem;
use App\Models\Setting;
use App\Models\User;
use App\Models\WooProduct;
use App\Shop\SeoRestore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Restoring the Yoast fields from the old site. Fictional products. */
class SeoRestoreTest extends TestCase
{
    use RefreshDatabase;

    private bool $withPlugin = true;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::write('seo_restore.url', 'https://oud.test');
        Setting::write('seo_restore.key', 'ck_oud', secret: true);
        Setting::write('seo_restore.secret', 'cs_oud', secret: true);

        Http::fake(function (Request $request) {
            $seo = fn (string $t, string $d, string $k) => $this->withPlugin ? ['mp_seo' => ['title' => $t, 'description' => $d, 'focus_keyword' => $k, 'noindex' => false]] : [];
            $p = fn (int $id, string $sku, string $slug, string $name, array $extra = []) => array_merge(
                ['id' => $id, 'sku' => $sku, 'slug' => $slug, 'name' => $name, 'global_unique_id' => '', 'attributes' => [], 'meta_data' => []], $extra);

            return Http::response(str_contains($request->url(), 'page=1') ? [
                $p(1, 'LH5041UHS-B2AG', 'iiyama-lh5041', 'iiyama LH5041', $seo('iiyama LH5041 kopen', 'Meta iiyama', 'iiyama LH5041')),
                $p(2, '', 'sony-vpl', 'Sony VPL', ['global_unique_id' => '4548736143456'] + $seo('Sony VPL beamer', 'Meta Sony', 'Sony VPL')),
                $p(3, 'OUD-1', 'scherm-oud', 'Scherm oud', $seo('Oud', 'Oud', 'oud')),
                $p(4, 'LEEG', 'leeg', 'Leeg product', $seo('', '', '')),
                $p(5, 'X-1', 'via-url', 'Via URL', $seo('Via URL titel', '', '')),
            ] : [], 200, ['X-WP-TotalPages' => '1']);
        });
    }

    public function test_seo_comes_back_into_empty_fields_as_concepts(): void
    {
        $iiyama = Product::create(['name' => 'iiyama LH5041', 'sku' => 'lh5041uhs-b2ag', 'content_status' => 'published']);
        $sony = Product::create(['name' => 'Sony', 'ean' => '4548736143456', 'content_status' => 'published', 'seo_title' => 'Al opnieuw ingevuld']);
        $leeg = Product::create(['name' => 'Leeg product', 'sku' => 'LEEG', 'content_status' => 'published']);
        $viaUrl = Product::create(['name' => 'Iets anders', 'content_status' => 'published']);
        WooProduct::create(['woo_id' => 900, 'product_id' => $viaUrl->id, 'permalink' => 'https://nieuw.test/product/via-url/']);

        (new RestoreSeo)->handle(app(SeoRestore::class));

        $iiyama->refresh();
        $this->assertSame('iiyama LH5041 kopen', $iiyama->seo_title);
        $this->assertSame('iiyama LH5041', $iiyama->focus_keyword);
        $this->assertSame('concept', $iiyama->content_status);

        // Already filled on the new site: kept; only the empty fields came back.
        $this->assertSame('Al opnieuw ingevuld', $sony->fresh()->seo_title);
        $this->assertSame('Meta Sony', $sony->fresh()->seo_description);

        $this->assertSame('Via URL titel', $viaUrl->fresh()->seo_title);
        $this->assertNull($leeg->fresh()->seo_title);

        $results = SeoRestoreItem::pluck('result', 'old_woo_id')->all();
        $this->assertSame(['restored', 'partly', 'not_found', 'no_seo', 'restored'], [$results[1], $results[2], $results[3], $results[4], $results[5]]);
        $this->assertSame('ean', SeoRestoreItem::where('old_woo_id', 2)->value('matched_by'));
        $this->assertSame('slug', SeoRestoreItem::where('old_woo_id', 5)->value('matched_by'));

        // The old site is only read, with its own key.
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://oud.test/wp-json/wc/v3/products') && $r->hasHeader('Authorization', 'Basic '.base64_encode('ck_oud:cs_oud')));
    }

    public function test_without_the_plugin_on_the_old_site_the_run_says_so(): void
    {
        $this->withPlugin = false;

        try {
            (new RestoreSeo)->handle(app(SeoRestore::class));
        } catch (\RuntimeException) {
        }

        $this->assertStringContainsString('installeer daar de plugin', JobRun::latest('id')->value('summary'));
    }

    public function test_report_screen(): void
    {
        Product::create(['name' => 'iiyama LH5041', 'sku' => 'LH5041UHS-B2AG']);
        (new RestoreSeo)->handle(app(SeoRestore::class));
        $this->actingAs(User::factory()->create());

        $this->get(SeoRestoreItemResource::getUrl())->assertOk()->assertSee('iiyama LH5041 kopen');
        Livewire::test(ListSeoRestoreItems::class)->set('activeTab', 'not_found')->assertSee('Scherm oud')->assertActionEnabled('run');
    }
}
