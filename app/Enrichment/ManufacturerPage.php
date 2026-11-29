<?php

namespace App\Enrichment;

use App\Models\BrandTerm;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Finds the product's page on the manufacturer's website, under strict rules:
 *  1. only for brands with website(s) set under Merkafspraken (Sony -> pro.sony);
 *  2. searched with Google (SerpAPI) inside that website only: "<model>" site:<domain>;
 *  3. the result must be on that website, and the page must mention the model number.
 * The page text (shortened) becomes extra input for the AI texts.
 */
class ManufacturerPage
{
    public const MAX_TEXT = 6000;

    /** Search results checked per domain. */
    private const CANDIDATES = 3;

    public static function available(): bool
    {
        return Setting::isSet('serpapi.key');
    }

    /** @return list<string> */
    public static function domains(?string $brand): array
    {
        return array_values(array_filter(array_map(
            fn ($d) => self::normaliseDomain((string) $d),
            (array) (BrandTerm::forBrand($brand)?->website_domains ?? []),
        )));
    }

    /** Look the page up (again) and store URL and text on the product. Returns a line for the run log. */
    public function lookup(Product $product, JobRun $run): string
    {
        $domains = self::domains($product->brand);
        $model = $product->sku;

        if ($domains === [] || ! self::available() || blank($model)) {
            return match (true) {
                $domains === [] => "Geen fabrikantwebsite ingesteld voor {$product->brand}",
                ! self::available() => 'Geen SerpAPI-sleutel ingesteld',
                default => 'Geen modelnummer (SKU) om op te zoeken',
            };
        }

        foreach ($domains as $domain) {
            foreach ($this->search("\"{$model}\" site:{$domain}", $domain) as $url) {
                $text = $this->pageText($url);

                if ($text !== null && self::mentions($text, $model)) {
                    $product->forceFill([
                        'manufacturer_url' => $url,
                        'manufacturer_text' => mb_substr($text, 0, self::MAX_TEXT),
                        'manufacturer_checked_at' => now(),
                    ])->saveQuietly();
                    $run->info("Fabrikantpagina: {$url}");

                    return "Fabrikantpagina gevonden: {$url}";
                }

                $run->info("Overgeslagen (model {$model} niet op de pagina): {$url}");
            }
        }

        $product->forceFill(['manufacturer_checked_at' => now()])->saveQuietly();

        return 'Geen fabrikantpagina gevonden op '.implode(', ', $domains);
    }

    /** @return list<string> result URLs on the allowed domain only */
    private function search(string $query, string $domain): array
    {
        $response = Http::timeout(30)->get('https://serpapi.com/search.json', [
            'engine' => 'google',
            'q' => $query,
            'gl' => 'nl',
            'hl' => 'nl',
            'num' => 10,
            'api_key' => Setting::read('serpapi.key'),
        ]);

        if ($response->failed()) {
            return [];
        }

        return collect($response->json('organic_results') ?? [])
            ->pluck('link')
            ->filter(fn ($link) => is_string($link) && self::onDomain($link, $domain))
            ->take(self::CANDIDATES)
            ->values()
            ->all();
    }

    /** The readable text of a page, or null. */
    private function pageText(string $url): ?string
    {
        try {
            $response = Http::timeout(20)->withUserAgent('Mozilla/5.0 (compatible; Makkelijkpresenteren-Backoffice)')->get($url);
        } catch (Throwable) {
            return null;
        }

        if ($response->failed() || ! str_contains((string) $response->header('Content-Type'), 'html')) {
            return null;
        }

        $html = substr($response->body(), 0, 2_000_000);
        $html = preg_replace('#<(script|style|noscript|svg|nav|footer|header)\b[^>]*>.*?</\1>#is', ' ', $html);
        $text = html_entity_decode(strip_tags(preg_replace('#<(br|p|li|h[1-6]|tr|div)\b#i', "\n<$1", $html)), ENT_QUOTES | ENT_HTML5);
        $text = trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n\s*\n+/", "\n", $text)));

        return $text !== '' ? $text : null;
    }

    /** The model number on the page, ignoring spaces, dashes and case (FWD-43XR35M2 = fwd 43xr35m2). */
    public static function mentions(string $text, string $model): bool
    {
        $norm = fn (string $s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s));

        return $norm($model) !== '' && str_contains($norm($text), $norm($model));
    }

    public static function onDomain(string $url, string $domain): bool
    {
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));

        return parse_url($url, PHP_URL_SCHEME) === 'https' && ($host === $domain || str_ends_with($host, '.'.$domain));
    }

    private static function normaliseDomain(string $domain): ?string
    {
        $domain = mb_strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain);
        $domain = trim(explode('/', $domain)[0]);
        $domain = preg_replace('/^www\./', '', $domain);

        return preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain) ? $domain : null;
    }
}
