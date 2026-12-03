<?php

namespace App\Enrichment;

use App\Models\BrandTerm;
use App\Models\ContentFinding;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\ShopConnection;
use Illuminate\Support\Facades\DB;

/**
 * Checks the product texts with fixed rules (no AI, changes nothing): another brand named in the text,
 * links to other sites, AI or template leftovers, duplicate texts and the SEO fields.
 * Findings are kept per product; one that someone ignored stays ignored as long as it is the same.
 */
class ContentAudit
{
    /** Brand names that are also ordinary words; too many false hits. */
    private const AMBIGUOUS_BRANDS = ['smart', 'neat', 'chief', 'vision', 'sound', 'one', 'link', 'go', 'audio', 'pro'];

    private const LEFTOVERS = [
        'als ai', 'als taalmodel', 'as an ai', 'language model', 'ik kan geen', 'i cannot',
        'lorem ipsum', '{{', '}}', '[productnaam', '[product', 'n/a', 'todo', '```', 'chatgpt',
    ];

    /** @var list<string>|null */
    private ?array $banned = null;

    public function run(JobRun $run): string
    {
        $brands = $this->brands();
        $allowedHosts = $this->allowedHosts();
        $duplicates = $this->duplicateGroups();
        $counts = array_fill_keys(array_keys(ContentFinding::TYPES), 0);
        $checked = 0;

        Product::query()->whereNotNull('content_status')->lazyById(200)->each(function (Product $product) use ($brands, $allowedHosts, $duplicates, &$counts, &$checked) {
            $checked++;
            $findings = $this->check($product, $brands, $allowedHosts, $duplicates);

            foreach ($findings as $f) {
                $counts[$f['type']]++;
            }

            $this->store($product, $findings);
        });

        $open = ContentFinding::query()->open()->count();
        $run->info(collect($counts)->filter()->map(fn ($n, $type) => ContentFinding::TYPES[$type].": {$n}")->implode(', ') ?: 'Geen bevindingen');

        return "{$checked} producten gecontroleerd, {$open} open bevindingen";
    }

    /**
     * @param  array<string, string>  $brands  lower-case => as written
     * @return list<array{type: string, severity: string, field: ?string, detail: string}>
     */
    public function check(Product $product, array $brands, array $allowedHosts, array $duplicates): array
    {
        $findings = [];
        $own = mb_strtolower((string) $product->brand);
        $texts = [
            'description' => (string) $product->description,
            'short_description' => (string) $product->short_description,
            'seo_title' => (string) $product->seo_title,
            'seo_description' => (string) $product->seo_description,
        ];

        foreach ($texts as $field => $html) {
            $plain = mb_strtolower(html_entity_decode(strip_tags($html), ENT_QUOTES));

            if ($plain === '') {
                continue;
            }

            // Another brand. A mount or accessory naming display brands is common, so this is "middel".
            foreach ($brands as $lower => $written) {
                if ($lower !== $own && ! str_contains($own, $lower) && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($lower, '/').'(?![\p{L}\p{N}])/u', $plain)) {
                    $findings[] = ['type' => 'other_brand', 'severity' => 'medium', 'field' => $field, 'detail' => "Noemt {$written}"];
                }
            }

            if ($field !== 'seo_title') {
                foreach ($this->banned ??= AiWriter::bannedPhrases() as $phrase) {
                    if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($phrase, '/').'(?![\p{L}\p{N}])/u', $plain)) {
                        $findings[] = ['type' => 'ai_phrase', 'severity' => 'low', 'field' => $field, 'detail' => "Bevat \"{$phrase}\""];
                    }
                }
            }

            foreach (self::LEFTOVERS as $needle) {
                if (str_contains($plain, $needle)) {
                    $findings[] = ['type' => 'leftover', 'severity' => 'high', 'field' => $field, 'detail' => "Bevat \"{$needle}\""];
                }
            }

            preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $html, $links);

            foreach ($links[1] ?? [] as $url) {
                $host = preg_replace('/^www\./', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST)));

                if ($host !== '' && ! $this->hostAllowed($host, $allowedHosts, $product)) {
                    $findings[] = ['type' => 'foreign_link', 'severity' => 'high', 'field' => $field, 'detail' => 'Link naar '.$host];
                }
            }
        }

        if ($hash = $this->textHash($product->description)) {
            $others = array_diff($duplicates[$hash] ?? [], [$product->id]);

            if ($others !== []) {
                $findings[] = ['type' => 'duplicate', 'severity' => 'medium', 'field' => 'description', 'detail' => 'Zelfde omschrijving als product '.implode(', ', array_map(fn ($id) => "#{$id}", array_slice($others, 0, 5)))];
            }
        }

        // SEO only matters for what is (or will be) in the shop.
        foreach (['seo_title' => 'SEO-titel', 'seo_description' => 'Metabeschrijving', 'focus_keyword' => 'Focus keyphrase'] as $field => $label) {
            if (blank($product->{$field})) {
                $findings[] = ['type' => 'seo_missing', 'severity' => 'low', 'field' => $field, 'detail' => "{$label} is leeg"];
            }
        }

        foreach (['seo_title' => 60, 'seo_description' => 160] as $field => $max) {
            if (mb_strlen((string) $product->{$field}) > $max) {
                $findings[] = ['type' => 'seo_length', 'severity' => 'low', 'field' => $field, 'detail' => mb_strlen($product->{$field})." tekens (hoogstens {$max})"];
            }
        }

        if (filled($product->focus_keyword) && filled($product->seo_title) && ! str_contains(mb_strtolower($product->seo_title), mb_strtolower($product->focus_keyword))) {
            $findings[] = ['type' => 'focus_missing', 'severity' => 'low', 'field' => 'seo_title', 'detail' => "\"{$product->focus_keyword}\" staat niet in de SEO-titel"];
        }

        return $findings;
    }

    /** Keep ignored findings, remove ones that no longer apply, add new ones. */
    private function store(Product $product, array $findings): void
    {
        $rows = collect($findings)->map(fn ($f) => $f + ['fingerprint' => hash('sha256', $f['type'].'|'.$f['field'].'|'.$f['detail'])])->keyBy('fingerprint');

        DB::transaction(function () use ($product, $rows) {
            ContentFinding::query()->where('product_id', $product->id)->whereNotIn('fingerprint', $rows->keys()->all() ?: [''])->delete();

            foreach ($rows as $fingerprint => $row) {
                ContentFinding::query()->firstOrCreate(['product_id' => $product->id, 'fingerprint' => $fingerprint], $row);
            }
        });
    }

    /** @return array<string, string> the brands the shop sells, lower-case => as written */
    private function brands(): array
    {
        return Product::query()->whereNotNull('brand')->distinct()->pluck('brand')
            ->mapWithKeys(fn ($b) => [mb_strtolower(trim($b)) => trim($b)])
            ->reject(fn ($b, $lower) => mb_strlen($lower) < 2 || in_array($lower, self::AMBIGUOUS_BRANDS, true))
            ->all();
    }

    /** @return list<string> the shop itself and every manufacturer website under Merkafspraken */
    private function allowedHosts(): array
    {
        $shop = preg_replace('/^www\./', '', (string) parse_url((string) ShopConnection::current()?->url, PHP_URL_HOST));

        return collect([$shop, 'makkelijkpresenteren.nl', 'icecat.biz', 'images.icecat.biz'])
            ->merge(BrandTerm::query()->pluck('website_domains')->flatten())
            ->filter()->map(fn ($h) => mb_strtolower(preg_replace('#^(https?://)?(www\.)?#', '', rtrim($h, '/'))))
            ->unique()->values()->all();
    }

    private function hostAllowed(string $host, array $allowed, Product $product): bool
    {
        $ownSite = preg_replace('/^www\./', '', mb_strtolower((string) parse_url((string) $product->manufacturer_url, PHP_URL_HOST)));

        foreach (array_filter([...$allowed, $ownSite]) as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, list<int>> text hash => product ids, only for texts shared by several products */
    private function duplicateGroups(): array
    {
        $groups = [];

        Product::query()->whereNotNull('description')->select(['id', 'description'])->lazyById(500)->each(function ($p) use (&$groups) {
            if ($hash = $this->textHash($p->description)) {
                $groups[$hash][] = $p->id;
            }
        });

        return array_filter($groups, fn ($ids) => count($ids) > 1);
    }

    private function textHash(?string $html): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', mb_strtolower(strip_tags((string) $html))));

        return mb_strlen($text) >= 100 ? md5($text) : null;
    }
}
