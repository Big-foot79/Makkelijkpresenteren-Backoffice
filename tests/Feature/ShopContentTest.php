<?php

namespace Tests\Feature;

use App\Enums\JobRunStatus;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\SupplierItems\Pages\ViewSupplierItem;
use App\Jobs\PublishProductContent;
use App\Jobs\SyncShopProducts;
use App\Jobs\TakeOverShopContent;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\ShopConnection;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\User;
use App\Models\WooCategory;
use App\Models\WooProduct;
use App\Shop\ShopContent;
use App\Shop\ShopSync;
use App\Shop\WooClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 4a: product content in the backoffice, taken over from and published to WooCommerce. Fictional data. */
class ShopContentTest extends TestCase
{
    use RefreshDatabase;

    private ShopConnection $shop;

    /** @var list<array{method: string, url: string, data: array}> */
    private array $writes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = ShopConnection::current();
        $this->shop->update(['url' => 'https://shop.test', 'consumer_key' => 'ck_test', 'consumer_secret' => 'cs_test', 'woo_version' => '9.8.5']);

        Http::fake(function (Request $request) {
            $url = $request->url();

            if ($request->method() !== 'GET') {
                $this->writes[] = ['method' => $request->method(), 'url' => $url, 'data' => $request->data()];
                $data = $request->data();
                $id = str_contains($url, 'products/101') ? 101 : 555;

                // WooCommerce gives downloaded images an id.
                $images = array_map(fn ($i, $n) => ['id' => $i['id'] ?? 9000 + $n, 'src' => $i['src'] ?? "https://shop.test/img/{$i['id']}.jpg", 'alt' => ''], $data['images'] ?? [], array_keys($data['images'] ?? []));

                return Http::response(array_merge($this->woo($id), ['images' => $images, 'name' => $data['name'] ?? 'x', 'sku' => $data['sku'] ?? 'SCR-65']), 200);
            }

            if (str_contains($url, 'products/categories')) {
                return Http::response(str_contains($url, 'page=1') ? [
                    ['id' => 10, 'name' => 'Beeldschermen', 'parent' => 0, 'count' => 5],
                    ['id' => 11, 'name' => 'Interactieve displays', 'parent' => 10, 'count' => 2],
                ] : [], 200, ['X-WP-TotalPages' => '1']);
            }

            return Http::response(str_contains($url, 'page=1') ? [$this->woo(101)] : [], 200, ['X-WP-TotalPages' => '1']);
        });
    }

    private function woo(int $id): array
    {
        return [
            'id' => $id, 'type' => 'simple', 'status' => 'publish', 'sku' => 'SCR-65', 'name' => 'Scherm 65 inch',
            'regular_price' => '499.00', 'sale_price' => '', 'stock_status' => 'instock', 'manage_stock' => false,
            'global_unique_id' => '8712345678906', 'permalink' => 'https://shop.test/p/scr-65',
            'short_description' => '<p>Kort</p>', 'description' => '<h2>Lang</h2>',
            'images' => [['id' => 77, 'src' => 'https://shop.test/img/77.jpg', 'alt' => 'Voorkant']],
            'attributes' => [
                ['id' => 3, 'name' => 'Resolutie', 'options' => ['3840 x 2160'], 'visible' => true],
                ['id' => 0, 'name' => 'Kleur', 'options' => ['Zwart'], 'visible' => true],
            ],
            'categories' => [['id' => 11, 'name' => 'Interactieve displays']],
            'meta_data' => [],
            'mp_seo' => ['title' => 'Scherm 65 inch kopen', 'description' => 'Meta', 'focus_keyword' => 'scherm 65 inch', 'noindex' => false],
            'date_modified_gmt' => '2026-11-29T08:00:00',
        ];
    }

    private function linked(): Product
    {
        $product = Product::create(['ean' => '8712345678906', 'sku' => 'SCR-65', 'name' => 'Scherm 65 inch', 'woo_id' => 101, 'webshop_price' => 499]);
        WooProduct::create(['woo_id' => 101, 'product_id' => $product->id, 'type' => 'simple', 'match_status' => 'linked', 'ean' => '8712345678906', 'ean_source' => 'gtin']);

        return $product;
    }

    public function test_the_shops_content_is_taken_over_once_and_categories_get_paths(): void
    {
        $product = $this->linked();

        (new TakeOverShopContent)->handle();
        (new ShopContent(WooClient::make()))->syncCategories();

        $product->refresh();
        $this->assertSame('published', $product->content_status);
        $this->assertSame('<h2>Lang</h2>', $product->description);
        $this->assertSame([['id' => 77, 'src' => 'https://shop.test/img/77.jpg', 'alt' => 'Voorkant']], $product->images);
        $this->assertSame('Resolutie', $product->specifications[0]['name']);
        $this->assertSame([11], $product->categories);
        $this->assertSame('scherm 65 inch', $product->focus_keyword);
        $this->assertSame('Beeldschermen > Interactieve displays', WooCategory::where('woo_id', 11)->value('path'));

        // Editing content makes it a concept again.
        $product->update(['seo_title' => 'Nieuwe titel']);
        $this->assertSame('concept', $product->fresh()->content_status);

        // A second take-over leaves own content alone.
        (new TakeOverShopContent)->handle();
        $this->assertSame('Nieuwe titel', $product->fresh()->seo_title);
    }

    public function test_publishing_sends_the_content_and_keeps_known_images_and_global_attributes(): void
    {
        $product = $this->linked();
        (new TakeOverShopContent)->handle();
        $product->refresh()->update([
            'name' => 'Scherm 65 inch 4K',
            'images' => [...$product->images, ['src' => 'https://cdn.test/zijkant.jpg']],
        ]);
        $this->shop->update(['is_active' => true]);
        Queue::fake();

        (new PublishProductContent($product->id))->handle();

        $put = collect($this->writes)->firstWhere('method', 'PUT');
        $this->assertStringEndsWith('products/101', $put['url']);
        $this->assertSame('Scherm 65 inch 4K', $put['data']['name']);
        $this->assertSame([['id' => 77], ['src' => 'https://cdn.test/zijkant.jpg']], $put['data']['images']);
        $this->assertSame(3, $put['data']['attributes'][0]['id']);                  // global attribute by id
        $this->assertArrayNotHasKey('name', $put['data']['attributes'][0]);
        $this->assertSame('Kleur', $put['data']['attributes'][1]['name']);         // custom attribute by name
        $this->assertSame([['id' => 11]], $put['data']['categories']);
        $this->assertSame('scherm 65 inch', $put['data']['mp_seo']['focus_keyword']);

        $product->refresh();
        $this->assertSame('published', $product->content_status);
        $this->assertSame(9001, $product->images[1]['id']); // the new image now has its shop id
        Queue::assertPushed(SyncShopProducts::class, fn ($job) => $job->productIds === [$product->id]);
    }

    public function test_a_supplier_article_becomes_a_new_shop_product(): void
    {
        $this->actingAs(User::factory()->create());
        $item = SupplierItem::create(['supplier_id' => Supplier::where('code', 'tdsynnex')->sole()->id, 'sku' => 'TD-5', 'ean' => '4006381333931', 'mpn' => 'CAM-1', 'brand' => 'Merk', 'description' => 'Conferentiecamera']);

        Livewire::test(ViewSupplierItem::class, ['record' => $item->getRouteKey()])
            ->callAction('add_to_shop')
            ->assertRedirect();

        $product = Product::where('ean', '4006381333931')->sole();
        $this->assertSame('concept', $product->content_status);
        $this->assertNull($product->woo_id);

        // Without a price there is nothing to publish.
        $this->shop->update(['is_active' => true]);
        $this->expectExceptionMessage('eerst een webshopprijs');
        (new ShopContent(WooClient::make()))->publish($product, JobRun::create(['type' => 't', 'label' => 't', 'status' => 'running']));
    }

    public function test_publishing_a_new_product_creates_it_and_links_it(): void
    {
        $product = Product::create(['ean' => '4006381333931', 'sku' => 'CAM-1', 'name' => 'Conferentiecamera', 'webshop_price' => 899, 'content_status' => 'concept']);
        $this->shop->update(['is_active' => true]);
        Queue::fake();

        (new PublishProductContent($product->id))->handle();

        $post = collect($this->writes)->firstWhere('method', 'POST');
        $this->assertStringEndsWith('wc/v3/products', $post['url']);
        $this->assertSame('CAM-1', $post['data']['sku']);
        $this->assertSame('899.00', $post['data']['regular_price']);
        $this->assertSame('4006381333931', $post['data']['global_unique_id']);
        $this->assertFalse($post['data']['manage_stock']);

        $this->assertSame(555, $product->fresh()->woo_id);
        $this->assertSame('linked', WooProduct::where('woo_id', 555)->value('match_status'));

        // The mirror is stored once-encoded and the follow-up sync works on it.
        $this->assertIsArray(WooProduct::where('woo_id', 555)->sole()->managed_meta);
        (new SyncShopProducts([$product->id]))->handle(app(ShopSync::class));
        $this->assertSame('shop.sync', JobRun::latest('id')->value('type'));
        $this->assertSame(JobRunStatus::Succeeded, JobRun::latest('id')->first()->status);

        // A value that was stored twice-encoded by the earlier version is still read correctly.
        DB::table('woo_products')->where('woo_id', 555)->update(['managed_meta' => json_encode(json_encode(['_mp_stock_label' => 'x']))]);
        $this->assertSame(['_mp_stock_label' => 'x'], WooProduct::where('woo_id', 555)->sole()->managed_meta);
    }

    public function test_nothing_is_published_while_writing_is_off(): void
    {
        $product = $this->linked();
        $this->expectExceptionMessage('niet op actief');

        (new ShopContent(WooClient::make()))->publish($product, JobRun::create(['type' => 't', 'label' => 't', 'status' => 'running']));
    }

    public function test_screens_render_and_edit_saves_content_as_concept(): void
    {
        $product = $this->linked();
        (new TakeOverShopContent)->handle();
        $this->actingAs(User::factory()->create());

        $this->get(ProductResource::getUrl('view', ['record' => $product]))->assertOk()->assertSee('Gepubliceerd')->assertSee('Scherm 65 inch kopen');

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertFormSet(['seo_title' => 'Scherm 65 inch kopen'])
            ->fillForm(['seo_description' => 'Nieuwe metabeschrijving'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('concept', $product->fresh()->content_status);
        $this->assertSame('Nieuwe metabeschrijving', $product->fresh()->seo_description);

        Livewire::test(ViewProduct::class, ['record' => $product->getRouteKey()])->assertActionVisible('publish')->assertActionDisabled('publish');
    }

    public function test_a_concept_can_be_deleted_but_a_shop_product_cannot(): void
    {
        $this->actingAs(User::factory()->create());
        $concept = Product::create(['ean' => '4548736143456', 'name' => 'Sony FWD-43XR35M2', 'content_status' => 'concept']);
        $inShop = $this->linked();

        Livewire::test(ViewProduct::class, ['record' => $concept->getRouteKey()])->callAction('delete');
        $this->assertNull(Product::find($concept->id));

        Livewire::test(ViewProduct::class, ['record' => $inShop->getRouteKey()])->assertActionHidden('delete');
    }
}
