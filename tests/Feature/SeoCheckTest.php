<?php

namespace Tests\Feature;

use App\Enrichment\SeoCheck;
use App\Filament\Resources\ContentProposals\ContentProposalResource;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Models\ContentProposal;
use App\Models\Product;
use App\Models\User;
use App\Models\WooProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Refinement 3: a Yoast-like SEO indication per product. Fictional products. */
class SeoCheckTest extends TestCase
{
    use RefreshDatabase;

    private function goodProduct(array $extra = []): Product
    {
        $body = str_repeat('Het scherm heeft een heldere 4K-weergave en is gemaakt voor dagelijks gebruik in vergaderruimtes. ', 16);

        return Product::create($extra + [
            'name' => 'iiyama ProLite LH5041UHS',
            'brand' => 'iiyama',
            'focus_keyword' => 'iiyama LH5041UHS',
            'seo_title' => 'iiyama LH5041UHS 50 inch 4K display voor signage',            // 51
            'seo_description' => 'De iiyama LH5041UHS is een 50 inch 4K-display voor 24/7 gebruik, met Android SoC, '
                .'HDMI en een helderheid van 500 cd/m². Zakelijk geleverd.',       // ~140
            'description' => '<h2>Productbeschrijving</h2><p>De iiyama LH5041UHS is een 50 inch 4K-scherm.</p><h3>Toelichting</h3><p>'.$body.'</p>',
        ]);
    }

    private function check(Product $product, string $key): ?string
    {
        return collect($product->seo_checks)->firstWhere('key', $key)['status'] ?? null;
    }

    public function test_a_well_set_up_product_scores_good(): void
    {
        $product = $this->goodProduct();
        WooProduct::create(['woo_id' => 1, 'product_id' => $product->id, 'permalink' => 'https://shop.test/product/iiyama-prolite-lh5041uhs-b2/']);
        $product->update(['seo_title' => $product->seo_title.' ']);   // re-check with the URL known

        $product = Product::find($product->id);
        app(SeoCheck::class)->store($product);
        $bad = collect($product->seo_checks)->where('status', '!=', 'good')->pluck('key')->all();

        $this->assertSame([], $bad);
        $this->assertSame(100, $product->seo_score);
    }

    public function test_weak_seo_scores_bad_and_says_why(): void
    {
        $product = Product::create(['name' => 'Beamer', 'seo_title' => 'Beamer', 'description' => '<p>Een beamer.</p>']);

        $this->assertSame('bad', SeoCheck::rating($product->seo_score));
        $this->assertSame('bad', $this->check($product, 'keyphrase'));
        $this->assertSame('bad', $this->check($product, 'title_length'));
        $this->assertSame('bad', $this->check($product, 'meta_length'));
        $this->assertSame('bad', $this->check($product, 'text_length'));
    }

    public function test_keyphrase_position_and_duplicates(): void
    {
        $first = $this->goodProduct();
        $second = $this->goodProduct(['name' => 'Tweede', 'seo_title' => 'Groot 4K display: iiyama LH5041UHS voor signage']);

        $this->assertSame('ok', $this->check($second, 'title_keyphrase'));
        $this->assertSame('bad', $this->check($second, 'keyphrase_unique'));
        $this->assertStringContainsString('iiyama ProLite LH5041UHS', collect($second->seo_checks)->firstWhere('key', 'keyphrase_unique')['detail']);

        // The first one only knows after the nightly refresh; archived products do not count.
        $this->assertSame('good', $this->check($first, 'keyphrase_unique'));
        app(SeoCheck::class)->refreshAll();
        $this->assertSame('bad', $this->check($first->fresh(), 'keyphrase_unique'));

        $second->update(['lifecycle' => 'archived']);
        app(SeoCheck::class)->refreshAll();
        $this->assertSame('good', $this->check($first->fresh(), 'keyphrase_unique'));
    }

    public function test_screens_show_the_indication_and_what_a_proposal_does(): void
    {
        $good = $this->goodProduct();
        $weak = Product::create(['name' => 'Beamer', 'focus_keyword' => 'Beamer X1', 'seo_title' => 'Beamer']);
        $this->actingAs(User::factory()->create());

        Livewire::test(ListProducts::class)
            ->filterTable('seo', 'bad')
            ->assertCanSeeTableRecords([$weak])
            ->assertCanNotSeeTableRecords([$good]);

        $this->get(\App\Filament\Resources\Products\ProductResource::getUrl('view', ['record' => $weak]))
            ->assertOk()->assertSee('SEO-indicatie')->assertSee('Lengte SEO-titel');

        $proposal = ContentProposal::create(['product_id' => $weak->id, 'field' => 'seo_title', 'current_value' => 'Beamer', 'proposed_value' => 'Beamer X1 laserprojector met 5000 lumen en WUXGA']);
        $html = ContentProposalResource::compare($proposal)->toHtml();
        $this->assertMatchesRegularExpression('/SEO-indicatie: .*\d+.*→.*\d+.*\(beter\)/s', $html);
    }
}
