<?php

namespace Tests\Feature;

use App\Enrichment\AiClient;
use App\Enrichment\AiWriter;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Jobs\WriteProductTexts;
use App\Models\Change;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 4c: product texts by AI (Claude or OpenAI), as a concept. Fictional data and answers. */
class AiTextsTest extends TestCase
{
    use RefreshDatabase;

    private const ANSWER = [
        'html_description' => '<h2>Productbeschrijving</h2><p>Een 50 inch 4K-scherm.</p><script>alert(1)</script><h3>Belangrijkste kenmerken</h3><ul><li>4K</li></ul><p><a href="javascript:alert(1)">x</a></p>',
        'short_description' => '50 inch 4K-scherm voor 24/7 gebruik.',
        'focus_keyphrase' => 'iiyama LH5041UHS',
        'seo_title' => 'iiyama LH5041UHS 50 inch 4K scherm',
        'seo_description' => 'Het iiyama LH5041UHS is een 50 inch 4K-scherm voor 24/7 gebruik in winkels en ontvangstruimtes.',
    ];

    private function product(): Product
    {
        return Product::create([
            'ean' => '4948570123537', 'name' => 'iiyama LH5041UHS', 'brand' => 'iiyama', 'sku' => 'LH5041UHS-B2AG',
            'description' => '<p>Oude tekst</p>', 'content_status' => 'published',
            'specifications' => [['id' => 0, 'name' => 'Resolutie', 'options' => ['3840 x 2160 Pixels'], 'visible' => true]],
        ]);
    }

    public function test_claude_writes_the_texts_as_a_concept_with_safe_html(): void
    {
        Setting::write('ai.provider', 'anthropic');
        Setting::write('ai.anthropic_key', 'sk-ant-test', secret: true);
        Setting::write('ai.instructions', 'Spreek de lezer aan met u.');

        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => "```json\n".json_encode(self::ANSWER)."\n```"]]])]);

        $product = $this->product();
        SupplierItem::create(['supplier_id' => Supplier::where('code', 'tdsynnex')->sole()->id, 'sku' => 'TD-1', 'ean' => '4948570123537', 'description' => 'IIYAMA LH5041UHS', 'long_description' => '50" 4K display for 24/7 use', 'weight_kg' => 12.6]);
        (new WriteProductTexts($product->id))->handle(app(AiWriter::class));

        $product->refresh();
        $this->assertSame('concept', $product->content_status);
        $this->assertStringContainsString('<h2>Productbeschrijving</h2>', $product->description);
        $this->assertStringNotContainsString('<script>', $product->description);
        $this->assertStringNotContainsString('javascript:', $product->description);
        $this->assertSame('<p>50 inch 4K-scherm voor 24/7 gebruik.</p>', $product->short_description);
        $this->assertSame('iiyama LH5041UHS', $product->focus_keyword);

        // The old text stays in the change history.
        $this->assertTrue(Change::query()->where('subject_id', $product->id)->get()->contains(fn ($c) => ($c->old_values['description'] ?? null) === '<p>Oude tekst</p>'));

        Http::assertSent(function (Request $r) {
            return $r->hasHeader('x-api-key', 'sk-ant-test')
                && $r['model'] === 'claude-sonnet-5-5'
                && str_contains($r['system'], 'Spreek de lezer aan met u.')
                && str_contains($r['messages'][0]['content'], 'Resolutie: 3840 x 2160 Pixels')
                && str_contains($r['messages'][0]['content'], 'Omschrijving distributeur: 50" 4K display for 24/7 use')
                && str_contains($r['messages'][0]['content'], 'Gewicht (distributeur): 12,6 kg')
                && str_contains($r['system'], 'Verzin geen toepassingen');
        });
    }

    public function test_openai_works_the_same_and_only_the_chosen_parts_change(): void
    {
        Setting::write('ai.provider', 'openai');
        Setting::write('ai.openai_key', 'sk-test', secret: true);
        Setting::write('ai.openai_model', 'gpt-5.1');

        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(self::ANSWER)]]]])]);

        $product = $this->product();
        (new WriteProductTexts($product->id, ['seo']))->handle(app(AiWriter::class));

        $product->refresh();
        $this->assertSame('<p>Oude tekst</p>', $product->description);
        $this->assertSame('iiyama LH5041UHS 50 inch 4K scherm', $product->seo_title);

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer sk-test') && $r['response_format']['type'] === 'json_object');
    }

    public function test_a_failing_model_is_a_failed_run_and_keys_never_leave_the_server(): void
    {
        Setting::write('ai.provider', 'anthropic');
        Setting::write('ai.anthropic_key', 'sk-ant-geheim', secret: true);
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'invalid x-api-key']], 401)]);

        $product = $this->product();

        try {
            (new WriteProductTexts($product->id))->handle(app(AiWriter::class));
        } catch (\RuntimeException) {
        }

        $this->assertStringContainsString('invalid x-api-key', JobRun::latest('id')->value('summary'));
        $this->assertSame('<p>Oude tekst</p>', $product->fresh()->description);

        $this->assertNotSame('sk-ant-geheim', Setting::query()->where('key', 'ai.anthropic_key')->value('value'));
        $this->actingAs(User::factory()->create());
        Livewire::test(Settings::class)->assertSet('data.ai.anthropic_key', null)->assertDontSee('sk-ant-geheim');
        $this->assertStringNotContainsString('sk-ant-geheim', Change::all()->toJson());
    }

    public function test_the_action_shows_only_when_ai_is_set_up(): void
    {
        $this->actingAs(User::factory()->create());
        $product = $this->product();

        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])->assertActionHidden('write_texts');

        Setting::write('ai.provider', 'anthropic');
        Setting::write('ai.anthropic_key', 'sk-ant-test', secret: true);
        $this->assertTrue(AiClient::configured());

        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])->assertActionVisible('write_texts');
    }
}
