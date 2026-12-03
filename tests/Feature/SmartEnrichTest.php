<?php

namespace Tests\Feature;

use App\Enrichment\ApplicationAdvisor;
use App\Enrichment\MountAdvisor;
use App\Enrichment\ProductFacts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\RelationManagers\MountSuggestionsRelationManager;
use App\Jobs\SmartEnrich;
use App\Models\MountSuggestion;
use App\Models\Product;
use App\Models\ShopConnection;
use App\Models\User;
use App\Shop\ShopContent;
use App\Shop\WooClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 4d: mount advice and "Geschikt voor", as proposals with a reason. Fictional products. */
class SmartEnrichTest extends TestCase
{
    use RefreshDatabase;

    private function spec(string $name, string $value): array
    {
        return ['id' => 0, 'name' => $name, 'options' => [$value], 'visible' => true];
    }

    private function product(string $name, array $specs, array $extra = []): Product
    {
        return Product::create(['name' => $name, 'content_status' => 'published', 'specifications' => $specs] + $extra);
    }

    private function display(): Product
    {
        return $this->product('Scherm 65 inch', [
            $this->spec('Beelddiagonaal', '165,1 cm (65")'),
            $this->spec('VESA maat', '400 x 400 mm'),
            $this->spec('Gewicht', '24,5 kg'),
            $this->spec('Helderheid', '500 cd/m²'),
            $this->spec('Bedrijfsuren', '24/7'),
        ], ['woo_id' => 10]);
    }

    private function mount(string $name, string $vesa, string $load, ?string $sizes = null, int $wooId = 20): Product
    {
        return $this->product($name, array_values(array_filter([
            $this->spec('Paneelmontage-interface', $vesa),
            $this->spec('Maximale belasting', $load),
            $sizes ? $this->spec('Compatibele schermgroottes', $sizes) : null,
        ])), ['woo_id' => $wooId]);
    }

    public function test_parsing(): void
    {
        $this->assertSame([[100, 100], [200, 200], [600, 400]], ProductFacts::patterns('100 x 100, 200 x 200, 600 x 400 mm'));
        $this->assertSame(12.6, ProductFacts::kg('12,6 kg'));
        $this->assertSame(0.8, ProductFacts::kg('800 g'));
        $this->assertSame(50.0, ProductFacts::inch('127 cm (50")'));
        $this->assertSame(75.0, ProductFacts::inch('190,5 cm'));
    }

    public function test_only_mounts_that_fit_vesa_weight_and_size_are_proposed(): void
    {
        $display = $this->display();
        $fits = $this->mount('Wandbeugel groot', '200 x 200, 400 x 400, 600 x 400 mm', '50 kg', '43" - 75"', 21);
        $tooWeak = $this->mount('Wandbeugel licht', '200 x 200, 400 x 400 mm', '20 kg', null, 22);
        $tooSmall = $this->mount('Wandbeugel klein', '75 x 75, 100 x 100, 200 x 200 mm', '40 kg', null, 23);
        $wrongSize = $this->mount('Wandbeugel kleine schermen', '200 x 200, 400 x 400 mm', '40 kg', '32" - 55"', 24);
        $noLoad = $this->product('Beugel zonder gegevens', [$this->spec('Paneelmontage-interface', '400 x 400 mm')]);

        $new = app(MountAdvisor::class)->run();

        $this->assertSame(1, $new);
        $suggestion = MountSuggestion::where('display_id', $display->id)->sole();
        $this->assertSame($fits->id, $suggestion->mount_id);
        $this->assertSame('VESA 400×400 staat in de lijst van de beugel; 24,5 kg past binnen max. 50 kg; 65" binnen 43–75"', $suggestion->reason);
    }

    public function test_accepting_a_mount_makes_it_an_upsell_and_a_rejection_stays(): void
    {
        $display = $this->display();
        $mount = $this->mount('Wandbeugel groot', '400 x 400 mm', '50 kg');
        app(MountAdvisor::class)->run();
        $suggestion = MountSuggestion::sole();

        $this->actingAs(User::factory()->create());
        Livewire::test(MountSuggestionsRelationManager::class, ['ownerRecord' => $display, 'pageClass' => ViewProduct::class])
            ->assertSee('Wandbeugel groot')
            ->callTableAction('accept', $suggestion);

        $display->refresh();
        $this->assertSame([$mount->id], $display->upsell_ids);
        $this->assertSame('concept', $display->content_status);

        // The shop gets the mount's WooCommerce id as upsell.
        $this->assertSame([20], (new ShopContent(new WooClient(ShopConnection::current()->fill(['consumer_key' => 'k', 'consumer_secret' => 's']))))->payload($display)['upsell_ids']);

        MountSuggestionsRelationManager::decide($suggestion->fresh(), false);
        app(MountAdvisor::class)->run();
        $this->assertSame('rejected', $suggestion->fresh()->status);
        $this->assertSame([], $display->fresh()->upsell_ids);
    }

    public function test_geschikt_voor_is_proposed_with_reasons_and_confirmed_by_a_person(): void
    {
        $display = $this->display();
        $board = $this->product('Interactief scherm 75 inch', [
            $this->spec('Beelddiagonaal', '190,5 cm (75")'),
            $this->spec('Touchscreen', 'Ja'),
            $this->spec('VESA maat', '600 x 400 mm'),
        ]);
        $projector = $this->product('Laserprojector', [], ['description' => '<p>Projector</p>', 'categories' => []]);

        (new SmartEnrich)->handle(app(MountAdvisor::class), app(ApplicationAdvisor::class));

        $this->assertSame(['status' => 'proposed', 'reason' => '24/7-gebruik, helderheid 500 cd/m²'], $display->fresh()->applications['signage']);
        $this->assertSame('touchscreen, 75" beeld', $board->fresh()->applications['education']['reason']);
        $this->assertNull($projector->fresh()->applications);

        app(ApplicationAdvisor::class)->decide($display->fresh(), ['signage']);
        $display->refresh();
        $this->assertSame('confirmed', $display->applications['signage']['status']);
        $this->assertSame(['Digital signage'], collect($display->specifications)->firstWhere('name', 'Geschikt voor')['options']);

        // A rejected proposal does not come back.
        app(ApplicationAdvisor::class)->decide($board->fresh(), []);
        (new SmartEnrich)->handle(app(MountAdvisor::class), app(ApplicationAdvisor::class));
        $this->assertSame('rejected', $board->fresh()->applications['education']['status']);
    }

    public function test_product_screen_shows_the_actions(): void
    {
        $display = $this->display();
        $this->actingAs(User::factory()->create());

        Livewire::test(ViewProduct::class, ['record' => $display->getRouteKey()])
            ->callAction('smart_enrich')
            ->assertActionVisible('applications');

        $this->assertArrayHasKey('signage', $display->fresh()->applications);
    }
}
