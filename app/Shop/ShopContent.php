<?php

namespace App\Shop;

use App\Models\Advice;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\WooProduct;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Product content between the backoffice and WooCommerce (phase 4: the backoffice owns it).
 *  - takeOver(): once, the content the shop already has becomes the starting point;
 *  - publish(): approved content goes to the shop; a product the shop does not have yet is created.
 * Price, stock status and EAN keep going through ShopSync.
 */
class ShopContent
{
    public function __construct(private readonly WooClient $client) {}

    /**
     * Copy the shop's content into linked products that have no content of their own yet.
     *
     * @param  list<int>|null  $productIds  null = all linked products without content
     */
    public function takeOver(JobRun $run, ?array $productIds = null): string
    {
        $products = Product::query()
            ->whereNotNull('woo_id')
            ->whereNull('content_status')
            ->when($productIds !== null, fn ($q) => $q->whereIn('id', $productIds))
            ->get()
            ->keyBy('woo_id');

        $taken = 0;

        foreach ($products->keys()->chunk(100) as $wooIds) {
            foreach ($this->client->paginate('products', ['include' => $wooIds->implode(','), 'status' => 'any']) as $raw) {
                $product = $products->get((int) $raw['id']);

                if (! $product) {
                    continue;
                }

                $content = (new WooProductData($raw))->content();
                $product->fill($content + ['content_status' => 'published', 'content_published_at' => now()])->save();
                $taken++;
            }
        }

        $run->info("Inhoud van {$taken} producten overgenomen uit de webshop");

        return "Inhoud van {$taken} producten overgenomen";
    }

    /** The shop's product categories, for the category choice on the product screen. */
    public function syncCategories(): int
    {
        $rows = [];

        foreach ($this->client->paginate('products/categories', ['orderby' => 'id']) as $c) {
            $rows[(int) $c['id']] = [
                'woo_id' => (int) $c['id'],
                'parent_woo_id' => ((int) ($c['parent'] ?? 0)) ?: null,
                'name' => html_entity_decode((string) $c['name'], ENT_QUOTES),
                'count' => (int) ($c['count'] ?? 0),
            ];
        }

        // "Parent > Child" paths, so a category is recognisable in a long list.
        foreach ($rows as $id => $row) {
            $path = [$row['name']];
            $parent = $row['parent_woo_id'];

            for ($depth = 0; $parent && isset($rows[$parent]) && $depth < 10; $depth++) {
                array_unshift($path, $rows[$parent]['name']);
                $parent = $rows[$parent]['parent_woo_id'];
            }

            $rows[$id]['path'] = implode(' > ', $path);
            $rows[$id]['created_at'] = $rows[$id]['updated_at'] = now();
        }

        DB::transaction(function () use ($rows) {
            DB::table('woo_categories')->whereNotIn('woo_id', array_keys($rows) ?: [0])->delete();

            if ($rows !== []) {
                DB::table('woo_categories')->upsert(array_values($rows), ['woo_id'], ['parent_woo_id', 'name', 'path', 'count', 'updated_at']);
            }
        });

        return count($rows);
    }

    /** Publish the product's content; creates the product in the shop when it is not there yet. */
    public function publish(Product $product, JobRun $run): string
    {
        if ($product->webshop_price === null) {
            throw new RuntimeException("{$product->name}: eerst een webshopprijs invullen.");
        }

        $payload = $this->payload($product);

        if ($product->woo_id) {
            $result = $this->client->update("products/{$product->woo_id}", $payload);
            $run->info("Bijgewerkt in de webshop: {$product->name} (Woo {$product->woo_id})");
        } else {
            $result = $this->client->create('products', $payload + array_filter([
                'type' => 'simple',
                'status' => 'publish',
                'sku' => $product->sku,
                'regular_price' => WooProductData::price($product->webshop_price),
                'sale_price' => WooProductData::price($product->sale_price),
                'global_unique_id' => $product->ean,
                'manage_stock' => false,
            ], fn ($v) => $v !== null && $v !== ''));
            $run->info("Aangemaakt in de webshop: {$product->name} (Woo {$result['id']})");
        }

        DB::transaction(function () use ($product, $result) {
            // Through the model, so the array cast encodes managed_meta (no json_encode here).
            $mirror = (new WooProductData($result))->mirror();
            $mirror['product_id'] = $product->id;
            $mirror['match_status'] = 'linked';

            WooProduct::query()->updateOrCreate(['woo_id' => $mirror['woo_id']], $mirror);

            // Images that the shop downloaded now have an id; keep those, so they are not uploaded again.
            $content = (new WooProductData($result))->content();

            $product->forceFill([
                'woo_id' => (int) $result['id'],
                'images' => $content['images'],
                'content_status' => 'published',
                'content_published_at' => now(),
            ])->save();
        });

        return "{$product->name} gepubliceerd";
    }

    public function payload(Product $product): array
    {
        return [
            'name' => $product->name,
            'short_description' => (string) $product->short_description,
            'description' => (string) $product->description,
            // Known images by id (no new upload), new ones by URL: the shop downloads them.
            'images' => array_values(array_map(
                fn (array $i) => isset($i['id']) ? ['id' => (int) $i['id']] : array_filter(['src' => $i['src'] ?? null, 'alt' => $i['alt'] ?? null]),
                array_filter($product->images ?? [], fn ($i) => ! empty($i['id']) || ! empty($i['src'])),
            )),
            'attributes' => array_values(array_map(fn (array $a, int $position) => array_filter([
                'id' => ! empty($a['id']) ? (int) $a['id'] : null,      // a global attribute (pa_*) keeps its id
                'name' => empty($a['id']) ? (string) $a['name'] : null,  // a custom one goes by name
                'options' => array_values(array_map('strval', (array) ($a['options'] ?? []))),
                'visible' => (bool) ($a['visible'] ?? true),
                'position' => $position,
            ], fn ($v) => $v !== null), $product->specifications ?? [], array_keys($product->specifications ?? []))),
            'categories' => array_map(fn ($id) => ['id' => (int) $id], $product->categories ?? []),
            // Accepted accessories (mount advice), as the shop's upsells; only those already in the shop.
            'upsell_ids' => Product::query()->whereIn('id', $product->upsell_ids ?? [])->whereNotNull('woo_id')->pluck('woo_id')->map(fn ($id) => (int) $id)->values()->all(),
            // "Ons advies", written by a person; the bridge plugin shows it as its own block.
            'meta_data' => [['key' => '_mp_advice', 'value' => ($advice = Advice::forShop($product)) ? json_encode($advice, JSON_UNESCAPED_UNICODE) : '']],
            'mp_seo' => [
                'title' => $product->seo_title,
                'description' => $product->seo_description,
                'focus_keyword' => $product->focus_keyword,
            ],
        ];
    }
}
