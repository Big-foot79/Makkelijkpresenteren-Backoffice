<?php

namespace Tests\Feature;

use App\Enrichment\AiWriter;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\TextTemplates\Pages\ManageTextTemplates;
use App\Jobs\WriteProductTexts;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\TextTemplate;
use App\Models\User;
use App\Models\WooCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Refinement 4: text structure per category. Fictional categories and products. */
class TextTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        WooCategory::create(['woo_id' => 10, 'name' => 'Beeldschermen', 'path' => 'Beeldschermen']);
        WooCategory::create(['woo_id' => 11, 'parent_woo_id' => 10, 'name' => 'Interactief', 'path' => 'Beeldschermen > Interactief']);
        WooCategory::create(['woo_id' => 20, 'name' => 'Overig', 'path' => 'Overig']);
    }

    private function template(string $name): TextTemplate
    {
        return TextTemplate::where('name', $name)->sole();
    }

    public function test_four_starting_templates_exist(): void
    {
        $this->assertSame(['Montage', 'Projectoren', 'Videoconferencing', 'Displays'], TextTemplate::orderBy('sort')->pluck('name')->all());
    }

    public function test_the_deepest_linked_category_wins_and_parents_count(): void
    {
        $this->template('Displays')->update(['category_ids' => [10]]);
        $board = TextTemplate::create(['name' => 'Touchscreens', 'category_ids' => [11], 'structure' => '<h2>Interactief</h2> ...', 'sort' => 9]);

        $display = Product::create(['name' => 'Scherm', 'categories' => [10]]);
        $interactive = Product::create(['name' => 'Touch', 'categories' => [11]]);

        $this->assertSame('Displays', TextTemplate::for($display)->name);
        $this->assertSame($board->id, TextTemplate::for($interactive)->id);

        $board->update(['is_active' => false]);
        $this->assertSame('Displays', TextTemplate::for($interactive)->name);   // via the parent
    }

    public function test_without_a_shop_category_the_supplier_category_words_decide(): void
    {
        $td = Supplier::where('code', 'tdsynnex')->sole();
        SupplierItem::create(['supplier_id' => $td->id, 'sku' => 'A', 'ean' => '8712345678906', 'category' => 'Flat panel-wandsteunen', 'is_listed' => true]);
        SupplierItem::create(['supplier_id' => $td->id, 'sku' => 'B', 'ean' => '8712345678913', 'category' => 'Data projectors', 'is_listed' => true]);

        // "steun" (Montage) comes before "display"/"scherm" (Displays): order matters.
        $this->assertSame('Montage', TextTemplate::for(Product::create(['name' => 'Beugel', 'ean' => '8712345678906']))->name);
        $this->assertSame('Projectoren', TextTemplate::for(Product::create(['name' => 'Beamer', 'ean' => '8712345678913']))->name);
        $this->assertNull(TextTemplate::for(Product::create(['name' => 'Kabel', 'categories' => [20]])));
    }

    public function test_the_ai_gets_the_structure_of_the_group(): void
    {
        Setting::write('ai.provider', 'openai');
        Setting::write('ai.openai_key', 'sk-test', secret: true);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['html_description' => '<h2>Productbeschrijving</h2><p>x</p>'])]]]])]);

        $this->template('Displays')->update(['category_ids' => [10], 'instructions' => 'Noem portret of landschap.']);
        $display = Product::create(['name' => 'Scherm', 'categories' => [11]]);
        $other = Product::create(['name' => 'Kabel', 'categories' => [20]]);

        (new WriteProductTexts($display->id, ['description']))->handle(app(AiWriter::class));
        (new WriteProductTexts($other->id, ['description']))->handle(app(AiWriter::class));

        $systems = collect(Http::recorded())->map(fn ($pair) => $pair[0]['messages'][0]['content']);
        $this->assertStringContainsString('<h3>Installatie en montage</h3> VESA-maat', $systems[0]);
        $this->assertStringContainsString('Voor deze productgroep (Displays): Noem portret of landschap.', $systems[0]);
        $this->assertStringContainsString('<h3>Technische toelichting</h3> 1 of 2', $systems[1]);
        $this->assertStringNotContainsString('Installatie en montage', $systems[1]);
    }

    public function test_screens(): void
    {
        $this->actingAs(User::factory()->create());
        $this->template('Displays')->update(['category_ids' => [10]]);
        $product = Product::create(['name' => 'Scherm', 'categories' => [10]]);

        Livewire::test(ManageTextTemplates::class)
            ->assertSee('Beeldschermen')
            ->assertSee('Installatie en montage')
            ->callAction('create', ['name' => 'Kabels', 'category_ids' => [20], 'structure' => '<h2>Productbeschrijving</h2> kort.', 'is_active' => true]);
        $this->assertSame([20], TextTemplate::where('name', 'Kabels')->sole()->category_ids);

        $this->get(ProductResource::getUrl('view', ['record' => $product]))->assertOk()->assertSee('Tekstopbouw')->assertSee('Displays');
    }
}
