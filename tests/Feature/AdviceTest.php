<?php

namespace Tests\Feature;

use App\Enrichment\AiWriter;
use App\Enrichment\ContentAudit;
use App\Enrichment\SeoCheck;
use App\Filament\Resources\Advices\AdviceResource;
use App\Filament\Resources\Advices\Pages\ManageAdvices;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Jobs\RunContentAudit;
use App\Jobs\WriteProductTexts;
use App\Models\Advice;
use App\Models\ContentFinding;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopConnection;
use App\Models\User;
use App\Shop\ShopContent;
use App\Shop\WooClient;
use App\Support\SafeHtml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 4f: "Ons advies" by a person, and keeping the AI base from sounding like AI. Fictional data. */
class AdviceTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name, array $extra = []): Product
    {
        return Product::create(['name' => $name, 'brand' => 'iiyama', 'content_status' => 'published', 'woo_id' => random_int(100, 99999)] + $extra);
    }

    private function payload(Product $product): array
    {
        $shop = new ShopContent(new WooClient(ShopConnection::current()->fill(['consumer_key' => 'k', 'consumer_secret' => 's'])));

        return json_decode(collect($shop->payload($product->fresh())['meta_data'])->firstWhere('key', '_mp_advice')['value'] ?: '[]', true);
    }

    public function test_one_advice_for_a_series_goes_to_the_shop_most_specific_first(): void
    {
        $a = $this->product('iiyama LH4341');
        $b = $this->product('iiyama LH5041');
        $series = Advice::create(['title' => 'LH-serie signage', 'application' => 'signage', 'body' => '<p onclick="x()">Draait bij ons in tientallen winkels <script>x</script>24/7.</p>', 'author_name' => 'Martijn', 'author_role' => 'Pro-Vision AV']);
        $series->products()->attach([$a->id, $b->id]);
        $own = Advice::create(['title' => 'LH5041 specifiek', 'body' => '<p>Voor een etalage in de zon niet helder genoeg.</p>']);
        $own->products()->attach($b->id);

        $this->assertSame('<p>Draait bij ons in tientallen winkels x24/7.</p>', $series->fresh()->body);   // cleaned

        $this->assertSame([['heading' => 'Ons advies voor digital signage', 'body' => '<p>Draait bij ons in tientallen winkels x24/7.</p>', 'author' => 'Martijn', 'role' => 'Pro-Vision AV']], $this->payload($a));
        $this->assertSame(['Ons advies', 'Ons advies voor digital signage'], array_column($this->payload($b), 'heading'));
        $this->assertSame([], $this->payload($this->product('Zonder')));

        // Changing the advice makes its products concepts, so it goes along with the next publish.
        $series->update(['body' => '<p>Nieuw.</p>']);
        $this->assertSame('concept', $a->fresh()->content_status);
    }

    public function test_writing_and_linking_from_the_screens(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Martijn']));
        $a = $this->product('iiyama LH4341');
        $b = $this->product('iiyama LH5041');
        $c = $this->product('Samsung QM55', ['brand' => 'Samsung']);

        Livewire::test(ViewProduct::class, ['record' => $a->getRouteKey()])
            ->callAction('advice', ['mode' => 'new', 'title' => 'LH-serie', 'application' => 'signage', 'body' => "Onze vaste keuze voor winkels.\n\n- draait 24/7\n- makkelijk te monteren", 'author_name' => 'Martijn', 'author_role' => 'Pro-Vision AV'])
            ->assertSee('Ons advies voor digital signage')
            ->assertSee('Onze vaste keuze voor winkels.');
        $this->assertSame('<p>Onze vaste keuze voor winkels.</p><ul><li>draait 24/7</li><li>makkelijk te monteren</li></ul>', Advice::sole()->body);
        $this->assertSame("Onze vaste keuze voor winkels.\n\n- draait 24/7\n- makkelijk te monteren", Advice::toText(Advice::sole()->body));

        $advice = Advice::sole();
        Livewire::test(ListProducts::class)->callTableBulkAction('attach_advice', [$b], ['advice_id' => $advice->id]);
        $this->assertSame([$a->id, $b->id], $advice->products()->orderBy('products.id')->pluck('products.id')->all());
        $this->assertSame('concept', $b->fresh()->content_status);

        Livewire::test(ListProducts::class)->filterTable('advice', false)->assertCanSeeTableRecords([$c])->assertCanNotSeeTableRecords([$a, $b]);
        Livewire::test(ManageAdvices::class)->assertSee('LH-serie')->assertSee('1 van de 3 producten');
    }

    public function test_proofreading_only_changes_the_language(): void
    {
        Setting::write('ai.provider', 'anthropic');
        Setting::write('ai.anthropic_key', 'sk-ant-test', secret: true);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['text' => 'Dit is onze vaste keuze.'])]]])]);
        $this->actingAs(User::factory()->create());

        $this->assertSame('Dit is onze vaste keuze.', AdviceResource::proofread('dit is onze vaste keus'));
        $this->assertNull(AdviceResource::proofread('  '));

        Http::assertSent(fn (Request $r) => str_contains($r['system'], 'Voeg niets toe'));
    }

    public function test_ai_phrases_are_banned_in_the_prompt_and_flagged_by_the_audit(): void
    {
        Setting::write('ai.provider', 'openai');
        Setting::write('ai.openai_key', 'sk-test', secret: true);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['short_description' => 'x'])]]]])]);

        $product = $this->product('Scherm', ['description' => '<p>Een naadloze ervaring, of je nu presenteert of streamt.</p>']);
        (new WriteProductTexts($product->id, ['short_description']))->handle(app(AiWriter::class));
        Http::assertSent(fn (Request $r) => str_contains($r['messages'][0]['content'], 'ze klinken als AI: naadloos, naadloze'));

        (new RunContentAudit)->handle(app(ContentAudit::class), app(SeoCheck::class));
        $this->assertEqualsCanonicalizing(['Bevat "naadloze"', 'Bevat "of je nu"'], ContentFinding::where('type', 'ai_phrase')->pluck('detail')->all());
    }

    public function test_safe_html_drops_attributes_and_bad_links(): void
    {
        $this->assertSame('<p>a <a href="https://x.nl" target="_blank" rel="noopener">b</a> <a>c</a></p>',
            SafeHtml::clean('<p style="x" onmouseover="y">a <a href="https://x.nl" onclick="z">b</a> <a href="javascript:alert(1)">c</a></p>'));
    }
}
