<?php

namespace Tests\Feature;

use App\Enrichment\Enricher;
use App\Enrichment\Icecat;
use App\Enums\UserRole;
use App\Filament\Pages\Settings;
use App\Filament\Resources\AttributeMappings\AttributeMappingResource;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Jobs\EnrichProduct;
use App\Models\IcecatSheet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 4b: product content from Open Icecat. The sheet below is a shortened, fictional example. */
class IcecatTest extends TestCase
{
    use RefreshDatabase;

    private const EAN = '4948570123537';

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(function (Request $request) {
            $this->calls++;

            if (! str_contains($request->url(), 'live.icecat.biz')) {
                return Http::response([], 404);
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if ($query['GTIN'] === '5901234123457') {
                return Http::response(['msg' => 'Error', 'Message' => 'Om toegang te krijgen tot de volledige Icecat-inhoud is een app_key vereist.'], 403);
            }

            if ($query['GTIN'] !== self::EAN) {
                return Http::response(['msg' => 'Error', 'Message' => 'The requested product is not present in the Icecat database'], 404);
            }

            return Http::response(['msg' => 'OK', 'data' => $this->sheet()]);
        });
    }

    private function sheet(): array
    {
        $feature = fn (string $name, string $value) => ['Feature' => ['Name' => ['Value' => $name]], 'PresentationValue' => $value];

        return [
            'GeneralInfo' => [
                'TitleInfo' => ['GeneratedIntTitle' => 'iiyama ProLite LH5041UHS-B2AG 50" 4K display'],
                'BrandInfo' => ['BrandName' => 'iiyama'],
                'BrandPartCode' => 'LH5041UHS-B2AG',
                'Category' => ['Name' => ['Value' => 'Beeldschermen voor bewegwijzering']],
                'SummaryDescription' => [
                    'ShortSummaryDescription' => 'iiyama ProLite, 127 cm (50"), 3840 x 2160 Pixels, 24/7',
                    'LongSummaryDescription' => 'Een 50 inch 4K-scherm voor 24/7 gebruik.',
                ],
                'GeneratedBulletPoints' => ['Values' => ['127 cm (50")', '500 cd/m²', '24/7']],
            ],
            'Image' => ['HighPic' => 'https://images.icecat.biz/img/1.jpg'],
            'Gallery' => [['Pic' => 'https://images.icecat.biz/img/1.jpg'], ['Pic' => 'https://images.icecat.biz/img/2.jpg']],
            'FeaturesGroups' => [
                ['FeatureGroup' => ['Name' => ['Value' => 'Beeldscherm']], 'Features' => [
                    $feature('Beeldschermdiagonaal', '127 cm (50")'),
                    $feature('Resolutie', '3840 x 2160 Pixels'),
                    $feature('Helderheid', '500 cd/m²'),
                    $feature('Kijkhoek, horizontaal', '178°'),
                    $feature('Kijkhoek, verticaal', '178°'),
                ]],
                ['FeatureGroup' => ['Name' => ['Value' => 'Gewicht en omvang']], 'Features' => [
                    $feature('Paneelmontage-interface', '400 x 400 mm'),
                    $feature('Gewicht (zonder voet)', '12,6 kg'),
                ]],
            ],
        ];
    }

    private function product(array $attributes = []): Product
    {
        return Product::create(array_merge(['ean' => self::EAN, 'name' => 'iiyama LH5041', 'brand' => 'iiyama', 'sku' => 'LH5041UHS-B2AG'], $attributes));
    }

    public function test_a_new_product_is_filled_from_icecat_as_a_concept(): void
    {
        $product = $this->product();

        (new EnrichProduct($product->id))->handle(app(Enricher::class));

        $product->refresh();
        $this->assertSame('concept', $product->content_status);
        $this->assertSame('iiyama ProLite LH5041UHS-B2AG 50" 4K display', $product->name);
        $this->assertStringContainsString('24/7 gebruik', $product->description);
        $this->assertStringContainsString('<li>500 cd/m²</li>', $product->description);
        $this->assertSame([['src' => 'https://images.icecat.biz/img/1.jpg'], ['src' => 'https://images.icecat.biz/img/2.jpg']], $product->images);

        $specs = collect($product->specifications)->mapWithKeys(fn ($a) => [$a['name'] => $a['options'][0]]);
        $this->assertSame('3840 x 2160 Pixels', $specs['Resolutie']);
        $this->assertSame('400 x 400 mm', $specs['VESA maat']);
        $this->assertSame('12,6 kg', $specs['Gewicht']);
        $this->assertSame('Kijkhoek, horizontaal: 178° | Kijkhoek, verticaal: 178°', $specs['Kijkhoek']);
        $this->assertSame(self::EAN, $specs['EAN nummer']);
    }

    public function test_a_shop_product_keeps_its_own_content_and_only_gets_missing_specifications(): void
    {
        $product = $this->product([
            'woo_id' => 937, 'description' => '<p>Eigen tekst</p>', 'content_status' => 'published',
            'specifications' => [['id' => 3, 'name' => 'Resolutie', 'options' => ['4K UHD'], 'visible' => true]],
        ]);

        (new EnrichProduct($product->id, ['texts', 'specifications']))->handle(app(Enricher::class));

        $product->refresh();
        $this->assertSame('iiyama LH5041', $product->name);           // a shop product keeps its name
        $this->assertSame('<p>Eigen tekst</p>', $product->description);
        $this->assertSame('4K UHD', $product->specifications[0]['options'][0]); // own value kept
        $this->assertContains('VESA maat', array_column($product->specifications, 'name'));
        $this->assertSame('concept', $product->content_status);
    }

    public function test_sheets_are_kept_and_not_asked_again_and_not_found_is_remembered(): void
    {
        app(Icecat::class)->sheet(self::EAN);
        app(Icecat::class)->sheet(self::EAN);
        $this->assertSame(1, $this->calls);

        $missing = app(Icecat::class)->sheet('8712345678906');
        $this->assertSame('not_found', $missing->status);
        $this->assertSame(2, $this->calls);

        $this->assertSame('full_only', app(Icecat::class)->sheet('5901234123457')->status);
        $this->calls--; // not counted below

        app(Icecat::class)->sheet(self::EAN, refresh: true);
        $this->assertSame(3, $this->calls);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'shopname=provisionav') && str_contains($r->url(), 'lang=NL'));
    }

    public function test_settings_mapping_and_product_screen(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);

        Livewire::test(Settings::class)
            ->assertSet('data.icecat.username', 'provisionav')
            ->set('data.icecat.username', 'anderaccount')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('anderaccount', Setting::read('icecat.username'));

        $this->get(AttributeMappingResource::getUrl())->assertOk()->assertSee('Paneelmontage-interface');

        $product = $this->product();
        app(Icecat::class)->sheet(self::EAN);
        $this->get(ProductResource::getUrl('view', ['record' => $product]))
            ->assertOk()->assertSee('Alle Icecat-kenmerken')->assertSee('Beeldschermdiagonaal');

        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('enrich', ['parts' => ['texts'], 'replace' => false, 'refresh' => false])
            ->assertHasNoActionErrors();
        $this->assertStringContainsString('24/7', $product->fresh()->description);

        // Staff cannot open the settings.
        $this->actingAs(User::factory()->create(['role' => UserRole::Staff]));
        $this->get(Settings::getUrl())->assertForbidden();
        $this->assertSame(1, IcecatSheet::count());
    }
}
