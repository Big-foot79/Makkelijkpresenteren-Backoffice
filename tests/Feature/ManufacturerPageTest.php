<?php

namespace Tests\Feature;

use App\Enrichment\AiWriter;
use App\Enrichment\ManufacturerPage;
use App\Jobs\WriteProductTexts;
use App\Models\BrandTerm;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The manufacturer's page as AI source: only on the brand's own website, only with the model on the page. Fictional data. */
class ManufacturerPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::write('ai.provider', 'anthropic');
        Setting::write('ai.anthropic_key', 'sk-ant-test', secret: true);
        Setting::write('serpapi.key', 'serp-test', secret: true);
        BrandTerm::create(['brand' => 'Sony', 'website_domains' => ['https://www.pro.sony/']]);

        Http::fake([
            'serpapi.com/*' => Http::response(['organic_results' => [
                ['link' => 'https://pro-sony.example.com/fwd-43xr35m2'],             // another site: never used
                ['link' => 'https://pro.sony/nl_NL/products/bravia-andere-serie'],   // right site, other model
                ['link' => 'https://pro.sony/nl_NL/products/fwd-43xr35m2'],
            ]]),
            'pro.sony/nl_NL/products/bravia-andere-serie' => Http::response('<html><body><h1>BRAVIA FW-55BZ35L</h1></body></html>', 200, ['Content-Type' => 'text/html']),
            'pro.sony/nl_NL/products/fwd-43xr35m2' => Http::response('<html><head><script>var x=1;</script></head><body><h1>FWD-43XR35M2</h1><p>43 inch professioneel BRAVIA-scherm, 24/7 bedrijf, 440 cd/m².</p></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
            'api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode([
                'html_description' => '<h2>Productbeschrijving</h2><p>x</p>', 'short_description' => 'x',
                'focus_keyphrase' => 'Sony FWD-43XR35M2', 'seo_title' => 'Sony FWD-43XR35M2', 'seo_description' => 'x',
            ])]]]),
        ]);
    }

    public function test_only_a_page_on_the_brands_website_that_mentions_the_model_is_used(): void
    {
        $product = Product::create(['ean' => '4548736143456', 'name' => 'Sony FWD-43XR35M2', 'brand' => 'SONY', 'sku' => 'FWD-43XR35M2']);

        (new WriteProductTexts($product->id))->handle(app(AiWriter::class));

        $product->refresh();
        $this->assertSame('https://pro.sony/nl_NL/products/fwd-43xr35m2', $product->manufacturer_url);
        $this->assertStringContainsString('440 cd/m²', $product->manufacturer_text);
        $this->assertStringNotContainsString('var x', $product->manufacturer_text);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'pro-sony.example.com'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'serpapi.com') && str_contains(urldecode($r->url()), '"FWD-43XR35M2" site:pro.sony'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.anthropic.com')
            && str_contains($r['messages'][0]['content'], '440 cd/m²')
            && str_contains($r['messages'][0]['content'], 'Fabrikant-URL: https://pro.sony/nl_NL/products/fwd-43xr35m2'));
    }

    public function test_brands_without_a_website_are_not_searched(): void
    {
        $product = Product::create(['ean' => '4948570123537', 'name' => 'iiyama LH5041', 'brand' => 'iiyama', 'sku' => 'LH5041UHS-B2AG']);

        (new WriteProductTexts($product->id))->handle(app(AiWriter::class));

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'serpapi.com'));
        $this->assertNull($product->fresh()->manufacturer_url);
    }

    public function test_domain_and_model_checks(): void
    {
        $this->assertTrue(ManufacturerPage::onDomain('https://pro.sony/x', 'pro.sony'));
        $this->assertTrue(ManufacturerPage::onDomain('https://www.pro.sony/x', 'pro.sony'));
        $this->assertFalse(ManufacturerPage::onDomain('https://pro.sony.evil.test/x', 'pro.sony'));
        $this->assertFalse(ManufacturerPage::onDomain('http://pro.sony/x', 'pro.sony'));
        $this->assertTrue(ManufacturerPage::mentions('Model fwd 43xr35m2 specs', 'FWD-43XR35M2'));
        $this->assertFalse(ManufacturerPage::mentions('Model FWD-43XR35', 'FWD-43XR35M2'));
        $this->assertSame(['pro.sony'], ManufacturerPage::domains('sony'));
    }
}
