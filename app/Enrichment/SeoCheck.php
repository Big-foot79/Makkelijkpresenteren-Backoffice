<?php

namespace App\Enrichment;

use App\Models\Product;
use Illuminate\Support\Str;

/**
 * A Yoast-like SEO indication: a set of checks on the focus keyphrase, SEO title, meta description and
 * description, each good / ok / bad, and a score of 0–100. It says whether the texts are set up well
 * for search engines, not whether they actually rank; that needs Search Console (phase 8).
 *
 * Duplicates (same focus keyphrase or SEO title on another product) are checked against the
 * database; archived products do not count.
 */
class SeoCheck
{
    public const FIELDS = ['focus_keyword', 'seo_title', 'seo_description', 'description'];

    public const RATINGS = ['good' => 'Goed', 'ok' => 'Kan beter', 'bad' => 'Slecht'];

    public static function rating(?int $score): ?string
    {
        return match (true) {
            $score === null => null,
            $score >= 75 => 'good',
            $score >= 45 => 'ok',
            default => 'bad',
        };
    }

    public static function color(?string $rating): string
    {
        return ['good' => 'success', 'ok' => 'warning', 'bad' => 'danger'][$rating] ?? 'gray';
    }

    /**
     * Check a product, optionally with some fields replaced (to see what a proposal would score).
     *
     * @param  array<string, ?string>  $override
     * @return array{score: int, checks: list<array{key: string, label: string, status: string, detail: string}>}
     */
    public function evaluate(Product $product, array $override = []): array
    {
        $get = fn (string $field) => trim((string) (array_key_exists($field, $override) ? $override[$field] : $product->{$field}));

        $keyphrase = $get('focus_keyword');
        $title = $get('seo_title');
        $meta = $get('seo_description');
        $html = $get('description');
        $text = $this->plain($html);
        $words = $this->words($text);
        $kp = $this->normalize($keyphrase);

        $checks = [];
        $add = function (string $key, string $label, string $status, string $detail) use (&$checks) {
            $checks[] = compact('key', 'label', 'status', 'detail');
        };

        // Focus keyphrase
        if ($kp === '') {
            $add('keyphrase', 'Focus keyphrase', 'bad', 'Geen focus keyphrase ingevuld; de andere controles op de keyphrase vallen af.');
        } else {
            $count = count($this->words($kp));
            $add('keyphrase', 'Focus keyphrase', $count <= 4 ? 'good' : 'ok', $count <= 4 ? "{$count} woorden." : "{$count} woorden; korter (hoogstens 4) is beter vindbaar.");

            $same = $this->others($product, 'focus_keyword', $keyphrase);
            $add('keyphrase_unique', 'Keyphrase uniek', $same === [] ? 'good' : 'bad', $same === []
                ? 'Geen ander product gebruikt deze keyphrase.'
                : 'Ook gebruikt door '.$this->list($same).'. Producten concurreren dan met elkaar in Google.');
        }

        // SEO title
        $len = mb_strlen($title);
        $add('title_length', 'Lengte SEO-titel', match (true) {
            $len >= 40 && $len <= 60 => 'good',
            $len >= 25 && $len <= 70 => 'ok',
            default => 'bad',
        }, $len === 0 ? 'Geen SEO-titel; Google toont dan de productnaam.' : "{$len} tekens (advies 40–60).");

        if ($kp !== '' && $title !== '') {
            $pos = mb_strpos($this->normalize($title), $kp);
            $add('title_keyphrase', 'Keyphrase in SEO-titel', match (true) {
                $pos === 0 => 'good',
                $pos !== false => 'ok',
                default => 'bad',
            }, match (true) {
                $pos === 0 => 'Staat vooraan.',
                $pos !== false => 'Staat erin, maar niet vooraan.',
                default => 'Staat er niet in.',
            });
        }

        if ($title !== '') {
            $same = $this->others($product, 'seo_title', $title);
            $add('title_unique', 'SEO-titel uniek', $same === [] ? 'good' : 'bad', $same === [] ? 'Geen ander product heeft deze titel.' : 'Zelfde titel als '.$this->list($same).'.');
        }

        // Meta description
        $len = mb_strlen($meta);
        $add('meta_length', 'Lengte metabeschrijving', match (true) {
            $len >= 120 && $len <= 156 => 'good',
            $len >= 80 && $len <= 170 => 'ok',
            default => 'bad',
        }, $len === 0 ? 'Geen metabeschrijving; Google kiest dan zelf een stuk tekst.' : "{$len} tekens (advies 120–156).");

        if ($kp !== '' && $meta !== '') {
            $in = str_contains($this->normalize($meta), $kp);
            $add('meta_keyphrase', 'Keyphrase in metabeschrijving', $in ? 'good' : 'bad', $in ? 'Staat erin.' : 'Staat er niet in.');
        }

        // Description
        $n = count($words);
        $add('text_length', 'Lengte omschrijving', match (true) {
            $n >= 200 => 'good',
            $n >= 100 => 'ok',
            default => 'bad',
        }, "{$n} woorden (advies minstens 200).");

        if ($kp !== '' && $n > 0) {
            $intro = $this->normalize($this->plain($this->firstParagraph($html)));
            $all = $this->normalize($text);
            $kpWords = $this->words($kp);
            $add('intro_keyphrase', 'Keyphrase in eerste alinea', match (true) {
                str_contains($intro, $kp) => 'good',
                collect($kpWords)->every(fn ($w) => str_contains($intro, $w)) || str_contains($all, $kp) => 'ok',
                default => 'bad',
            }, match (true) {
                str_contains($intro, $kp) => 'Staat in de eerste alinea.',
                str_contains($all, $kp) => 'Staat in de tekst, niet in de eerste alinea.',
                default => 'Staat niet letterlijk in de eerste alinea.',
            });

            $hits = substr_count(' '.implode(' ', $words).' ', ' '.$kp.' ');
            $density = $hits * count($kpWords) / $n * 100;
            $add('density', 'Keyphrase-dichtheid', match (true) {
                $hits === 0 => 'bad',
                $density > 3.5 => 'bad',
                $density < 0.5 => 'ok',
                default => 'good',
            }, match (true) {
                $hits === 0 => 'Komt niet letterlijk in de tekst voor.',
                $density > 3.5 => "{$hits}× (".number_format($density, 1, ',', '').'%); te vaak, dat leest als spam.',
                default => "{$hits}× (".number_format($density, 1, ',', '').'%; advies 0,5–3%).',
            });
        }

        if ($n > 0) {
            $headings = preg_match_all('/<h[23][\s>]/i', $html);
            $add('subheadings', 'Tussenkoppen', $headings > 0 ? 'good' : 'ok', $headings > 0 ? "{$headings} tussenkoppen." : 'Geen tussenkoppen (h2/h3).');
        }

        // URL
        $slug = $this->slug($product);
        if ($kp !== '' && $slug !== null) {
            $in = collect($this->words($kp))->every(fn ($w) => str_contains($slug, Str::slug($w)));
            $add('slug_keyphrase', 'Keyphrase in URL', $in ? 'good' : 'ok', $in ? 'Staat in de URL.' : "Niet alle woorden staan in de URL ({$slug}). De URL veranderen kost een doorverwijzing; alleen doen als het echt beter is.");
        }

        $points = ['good' => 2, 'ok' => 1, 'bad' => 0];
        $score = (int) round(collect($checks)->sum(fn ($c) => $points[$c['status']]) / (2 * count($checks)) * 100);

        return ['score' => $score, 'checks' => $checks];
    }

    /** Store the score on the product without touching the content status. */
    public function store(Product $product): void
    {
        $result = $this->evaluate($product);
        $product->forceFill(['seo_score' => $result['score'], 'seo_checks' => $result['checks']]);
    }

    /** Re-check every product (nightly, with the content audit): duplicates change when other products change. */
    public function refreshAll(): int
    {
        $count = 0;

        Product::query()->lazyById(200)->each(function (Product $product) use (&$count) {
            $this->store($product);

            if ($product->isDirty(['seo_score', 'seo_checks'])) {
                $product->saveQuietly();
                $count++;
            }
        });

        return $count;
    }

    /** @return list<int> other products with the same value (case-insensitive), archived ones excluded */
    private function others(Product $product, string $field, string $value): array
    {
        return Product::query()
            ->whereRaw('lower(trim('.$field.')) = ?', [mb_strtolower(trim($value))])
            ->when($product->exists, fn ($q) => $q->whereKeyNot($product->id))
            ->where(fn ($q) => $q->whereNull('lifecycle')->orWhere('lifecycle', '!=', 'archived'))
            ->limit(5)
            ->pluck('id')
            ->all();
    }

    private function list(array $ids): string
    {
        return Product::query()->whereKey($ids)->pluck('name')->map(fn ($n) => Str::limit($n, 40))->implode(', ');
    }

    private function slug(Product $product): ?string
    {
        $url = $product->wooProduct?->permalink;

        return $url ? (string) Str::of(parse_url($url, PHP_URL_PATH) ?? '')->trim('/')->afterLast('/') : null;
    }

    private function plain(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<\/(p|li|h\d)>/i', ' $0', $html)), ENT_QUOTES | ENT_HTML5)));
    }

    private function firstParagraph(string $html): string
    {
        return preg_match('/<p[^>]*>(.*?)<\/p>/is', $html, $m) ? $m[1] : Str::limit(strip_tags($html), 300);
    }

    /** Lowercase, punctuation to spaces: "iiyama ProLite LH5041UHS-B2" and "iiyama prolite lh5041uhs b2" match. */
    private function normalize(string $text): string
    {
        return implode(' ', $this->words($text));
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
    }
}
