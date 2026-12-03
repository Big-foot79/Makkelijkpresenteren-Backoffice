<?php

namespace App\Shop;

use App\Models\JobRun;
use App\Models\Product;
use App\Models\SeoRestoreItem;
use App\Models\Setting;
use App\Models\ShopConnection;
use App\Models\WooProduct;
use RuntimeException;

/**
 * Brings back the Yoast fields (SEO title, meta description, focus keyphrase) from the old site.
 * Reads the old site only (its own read-only key, with the bridge plugin installed there). Each old
 * product is matched to a backoffice product by SKU, then EAN, then URL name (slug), then exact name.
 * Only empty fields are filled; the product's content becomes a concept to be published.
 */
class SeoRestore
{
    public static function configured(): bool
    {
        return Setting::isSet('seo_restore.url') && Setting::isSet('seo_restore.key') && Setting::isSet('seo_restore.secret');
    }

    public function oldShop(): WooClient
    {
        if (! self::configured()) {
            throw new RuntimeException('Vul eerst de oude site en de leessleutel in (Systeem → Instellingen → SEO herstellen).');
        }

        // Never saved, never active: this connection can only read.
        return new WooClient(new ShopConnection([
            'name' => 'Oude site',
            'url' => Setting::read('seo_restore.url'),
            'consumer_key' => Setting::read('seo_restore.key'),
            'consumer_secret' => Setting::read('seo_restore.secret'),
            'is_active' => false,
        ]));
    }

    public function run(JobRun $run, ?WooClient $client = null): string
    {
        $client ??= $this->oldShop();
        $index = $this->index();
        $counts = array_fill_keys(array_keys(SeoRestoreItem::RESULTS), 0);
        $seen = 0;

        foreach ($client->paginate('products', ['status' => 'any', 'orderby' => 'id', 'order' => 'asc']) as $raw) {
            $seen++;

            if ($seen === 1 && ! array_key_exists('mp_seo', $raw)) {
                throw new RuntimeException('De oude site geeft geen SEO-velden: installeer daar de plugin "Makkelijkpresenteren Backoffice Bridge".');
            }

            $data = new WooProductData($raw);
            [$ean] = $data->ean();
            $seo = (array) ($raw['mp_seo'] ?? []);
            $old = [
                'seo_title' => self::clean($seo['title'] ?? null),
                'seo_description' => self::clean($seo['description'] ?? null),
                'focus_keyword' => self::clean($seo['focus_keyword'] ?? null),
            ];

            [$product, $by] = $this->match($index, $raw['sku'] ?? null, $ean, $raw['slug'] ?? null, $raw['name'] ?? null);
            $result = $this->apply($product, $old);
            $counts[$result]++;

            SeoRestoreItem::query()->updateOrCreate(['old_woo_id' => (int) $raw['id']], $old + [
                'name' => html_entity_decode((string) ($raw['name'] ?? ''), ENT_QUOTES),
                'sku' => ($raw['sku'] ?? '') ?: null,
                'ean' => $ean,
                'slug' => $raw['slug'] ?? null,
                'product_id' => $product?->id,
                'matched_by' => $by,
                'result' => $result,
            ]);
        }

        $run->info(collect($counts)->filter()->map(fn ($n, $r) => SeoRestoreItem::RESULTS[$r].": {$n}")->implode(', '));

        return "{$seen} producten op de oude site: {$counts['restored']} hersteld, {$counts['partly']} deels, {$counts['not_found']} niet gekoppeld";
    }

    /** Fill only empty fields. */
    private function apply(?Product $product, array $old): string
    {
        if (! $product) {
            return 'not_found';
        }

        if (array_filter($old) === []) {
            return 'no_seo';
        }

        $fill = array_filter($old, fn ($value, $field) => $value !== null && blank($product->{$field}), ARRAY_FILTER_USE_BOTH);

        if ($fill === []) {
            return 'kept';
        }

        $product->fill($fill)->save(); // content becomes a concept

        return count($fill) === count(array_filter($old)) ? 'restored' : 'partly';
    }

    /** @return array{0: ?Product, 1: ?string} */
    private function match(array $index, ?string $sku, ?string $ean, ?string $slug, ?string $name): array
    {
        $tries = [
            'sku' => $sku ? mb_strtolower(trim($sku)) : null,
            'ean' => $ean,
            'slug' => $slug ? mb_strtolower($slug) : null,
            'name' => $name ? mb_strtolower(trim(html_entity_decode($name, ENT_QUOTES))) : null,
        ];

        foreach ($tries as $by => $key) {
            if ($key !== null && $key !== '' && isset($index[$by][$key])) {
                return [Product::find($index[$by][$key]), $by];
            }
        }

        return [null, null];
    }

    /** Lookup tables of the backoffice products: sku, ean, slug (from the new site's URL), name. */
    private function index(): array
    {
        $index = ['sku' => [], 'ean' => [], 'slug' => [], 'name' => []];

        foreach (Product::query()->get(['id', 'sku', 'ean', 'name']) as $p) {
            if ($p->sku) {
                $index['sku'][mb_strtolower(trim($p->sku))] ??= $p->id;
            }

            if ($p->ean) {
                $index['ean'][$p->ean] ??= $p->id;
            }

            $index['name'][mb_strtolower(trim($p->name))] ??= $p->id;
        }

        foreach (WooProduct::query()->whereNotNull('product_id')->whereNotNull('permalink')->get(['product_id', 'permalink']) as $w) {
            $slug = basename(rtrim((string) parse_url($w->permalink, PHP_URL_PATH), '/'));

            if ($slug !== '') {
                $index['slug'][mb_strtolower($slug)] ??= $w->product_id;
            }
        }

        return $index;
    }

    private static function clean(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }
}
