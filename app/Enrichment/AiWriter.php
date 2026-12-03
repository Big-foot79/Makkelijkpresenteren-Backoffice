<?php

namespace App\Enrichment;

use App\Models\ContentProposal;
use App\Models\IcecatSheet;
use App\Models\JobRun;
use App\Models\Product;
use App\Models\SeoRestoreItem;
use App\Models\Setting;
use App\Models\SupplierItem;
use App\Models\TextTemplate;
use App\Models\WooCategory;
use App\Support\SafeHtml;

/**
 * Writes the product texts with AI, based on the n8n prompt (docs/VERRIJKING.md): only from the data
 * given, neutral and factual, correct Dutch. The result is a concept for approval.
 */
class AiWriter
{
    public const PARTS = [
        'description' => 'Omschrijving',
        'short_description' => 'Korte omschrijving',
        'seo' => 'SEO-titel, metabeschrijving en focus keyphrase',
    ];

    private const SYSTEM = <<<'TXT'
        Je bent technisch contentspecialist en SEO-expert voor makkelijkpresenteren.nl, een Nederlandse
        webshop voor audiovisuele apparatuur (displays, projectoren, videoconferencing, montage) voor
        zakelijke klanten en onderwijs.

        Regels:
        - Schrijf in correct, zakelijk Nederlands. Neutraal en feitelijk, geen superlatieven of marketingtaal.
        - Gebruik uitsluitend de aangeleverde productgegevens. Verzin geen specificaties, prijzen,
          garanties of eigenschappen. Ontbreekt iets, laat het weg.
        - Noem geen prijzen, voorraad of levertijden.
        - Is er weinig informatie, houd de tekst dan kort. Verzin geen toepassingen, doelgroepen of
          omgevingen (zoals onderwijs of retail) als die niet in de gegevens staan.

        Antwoord met alleen één JSON-object, zonder uitleg eromheen, met deze sleutels:
        - "html_description": HTML met deze opbouw:
        {{STRUCTURE}}
          Is er een fabrikant-URL, sluit dan af met
          <p><a href="URL" target="_blank" rel="noopener">Meer informatie bij de fabrikant</a></p>.
          Alleen de tags h2, h3, p, ul, li, strong, a.
        - "short_description": 1 of 2 zinnen, zonder HTML.
        - "focus_keyphrase": 2 tot 4 woorden die letterlijk in de productgegevens voorkomen (meestal merk + model
          of producttype). Kies er een die niet in de lijst met keyphrases van andere producten staat.
        - "seo_title": 40 tot 60 tekens, die begint met de focus keyphrase.
        - "seo_description": 120 tot 155 tekens, met de focus keyphrase.
        Zet de focus keyphrase letterlijk in de eerste alinea van de omschrijving, en verder hoogstens 1 of 2 keer.
        TXT;

    /** The structure when no text template fits the product. */
    public const DEFAULT_STRUCTURE = <<<'TXT'
        <h2>Productbeschrijving</h2> een samenvatting van 2 tot 4 zinnen.
        <h3>Belangrijkste kenmerken</h3> een <ul> van 3 tot 5 punten.
        <h3>Technische toelichting</h3> 1 of 2 alinea's.
        TXT;

    public function __construct(private readonly AiClient $ai, private readonly ManufacturerPage $pages) {}

    /** @param list<string> $parts keys of PARTS */
    public function write(Product $product, JobRun $run, array $parts = ['description', 'short_description', 'seo']): string
    {
        // The manufacturer's page as an extra source (only on the brand's own website; see ManufacturerPage).
        if (ManufacturerPage::domains($product->brand) !== [] && ManufacturerPage::available()
            && (! $product->manufacturer_checked_at || $product->manufacturer_checked_at->lt(now()->subDays(30)))) {
            $run->info($this->pages->lookup($product, $run));
        }

        $examples = in_array('seo', $parts, true) ? $this->examples($product) : [];
        $input = $this->input($product);

        if ($examples !== []) {
            $input .= "\n\nVoorbeelden van SEO die de webshop zelf schreef. Volg deze stijl, opbouw en lengte; "
                ."neem geen tekst letterlijk over:\n".json_encode($examples, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $run->info(count($examples).' eigen SEO-voorbeelden meegegeven');
        }

        if (in_array('seo', $parts, true) && ($used = $this->usedKeyphrases($product)) !== []) {
            $input .= "\n\nFocus keyphrases van andere producten (niet opnieuw gebruiken):\n- ".implode("\n- ", $used);
        }

        $template = in_array('description', $parts, true) ? $this->template($product) : null;
        $run->info($template ? "Tekstopbouw: {$template->name}" : 'Tekstopbouw: standaard (geen sjabloon past)');

        $before = $product->seo_score;
        $answer = $this->ai->json($this->system($template), $input);
        $run->info('Model: '.AiClient::provider().' / '.AiClient::model());

        $changes = [];

        if (in_array('description', $parts, true) && filled($answer['html_description'] ?? null)) {
            $changes['description'] = self::cleanHtml((string) $answer['html_description']);
        }

        if (in_array('short_description', $parts, true) && filled($answer['short_description'] ?? null)) {
            $changes['short_description'] = '<p>'.e(strip_tags((string) $answer['short_description'])).'</p>';
        }

        if (in_array('seo', $parts, true)) {
            $changes += array_filter([
                'focus_keyword' => self::plain($answer['focus_keyphrase'] ?? null, 100),
                'seo_title' => self::plain($answer['seo_title'] ?? null, 120),
                'seo_description' => self::plain($answer['seo_description'] ?? null, 320),
            ]);

            foreach (['seo_title' => 60, 'seo_description' => 160] as $field => $max) {
                if (isset($changes[$field]) && mb_strlen($changes[$field]) > $max) {
                    $run->warning("{$field} is ".mb_strlen($changes[$field])." tekens (advies: hoogstens {$max})");
                }
            }
        }

        if ($changes === []) {
            return 'Het AI-antwoord bevatte geen bruikbare tekst';
        }

        // Empty fields are filled directly; fields with text get a proposal next to the current text.
        $direct = array_filter($changes, fn ($value, $field) => blank($product->{$field}), ARRAY_FILTER_USE_BOTH);
        $proposals = array_diff_key($changes, $direct);

        if ($direct !== []) {
            $product->fill($direct + ['content_status' => 'concept'])->save();
        }

        foreach ($proposals as $field => $value) {
            // A newer proposal replaces an open older one for the same field.
            ContentProposal::query()->open()->where('product_id', $product->id)->where('field', $field)->delete();

            if (trim((string) $product->{$field}) !== trim($value)) {
                ContentProposal::create(['product_id' => $product->id, 'field' => $field, 'current_value' => $product->{$field}, 'proposed_value' => $value]);
            }
        }

        $seo = app(SeoCheck::class);
        $run->info('SEO-indicatie: '.($before ?? '—').' → '.$product->seo_score
            .($proposals ? ', met de voorstellen '.$seo->evaluate($product, $proposals)['score'] : ''));

        return collect([
            $direct ? 'ingevuld: '.collect(array_keys($direct))->map(fn ($f) => ContentProposal::FIELDS[$f] ?? $f)->implode(', ') : null,
            $proposals ? 'voorstel: '.collect(array_keys($proposals))->map(fn ($f) => ContentProposal::FIELDS[$f] ?? $f)->implode(', ') : null,
        ])->filter()->implode('; ');
    }

    /** @return list<string> keyphrases of other products of the same brand (the likely duplicates) */
    private function usedKeyphrases(Product $product): array
    {
        return Product::query()
            ->whereKeyNot($product->id)
            ->whereNotNull('focus_keyword')
            ->when($product->brand, fn ($q) => $q->where('brand', $product->brand))
            ->limit(40)
            ->pluck('focus_keyword')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * SEO the shop wrote by hand (restored from the old site), as examples of its style: same brand
     * first, then same shop category, then any. Only SEO; the old descriptions were not hand-written.
     *
     * @return list<array{product: string, seo_title: string, seo_description: ?string, focus_keyphrase: ?string}>
     */
    public function examples(Product $product, int $max = 5): array
    {
        if (Setting::read('ai.use_examples', '1') !== '1') {
            return [];
        }

        $pool = SeoRestoreItem::query()
            ->whereIn('result', ['restored', 'partly', 'kept'])
            ->whereNotNull('seo_title')
            ->where(fn ($q) => $q->whereNull('product_id')->orWhere('product_id', '!=', $product->id))
            ->with('product:id,brand,categories')
            ->get();

        $brand = mb_strtolower((string) $product->brand);
        $categories = $product->categories ?? [];

        return $pool
            ->sortByDesc(fn (SeoRestoreItem $i) => (mb_strtolower((string) $i->product?->brand) === $brand && $brand !== '' ? 2 : 0)
                + (array_intersect($i->product?->categories ?? [], $categories) !== [] ? 1 : 0))
            ->take($max)
            ->map(fn (SeoRestoreItem $i) => array_filter([
                'product' => $i->name,
                'seo_title' => $i->seo_title,
                'seo_description' => $i->seo_description,
                'focus_keyphrase' => $i->focus_keyword,
            ]))
            ->values()
            ->all();
    }

    private function system(?TextTemplate $template = null): string
    {
        $structure = collect(explode("\n", trim($template?->structure ?: self::DEFAULT_STRUCTURE)))
            ->map(fn ($line) => '  '.trim($line))->implode("\n");
        $banned = self::bannedPhrases();
        $extra = collect([
            $banned !== [] ? 'Gebruik deze woorden en uitdrukkingen nergens; ze klinken als AI: '.implode(', ', $banned).'.' : null,
            $template?->instructions ? 'Voor deze productgroep ('.$template->name.'): '.trim($template->instructions) : null,
            trim((string) Setting::read('ai.instructions')) ?: null,
        ])->filter();

        return str_replace('{{STRUCTURE}}', $structure, self::SYSTEM)
            .($extra->isNotEmpty() ? "\n\nExtra instructies van de webshop:\n".$extra->implode("\n") : '');
    }

    /** @return list<string> phrases that make a text sound like AI (Instellingen → AI-teksten) */
    public static function bannedPhrases(): array
    {
        return collect(preg_split('/\R/', (string) Setting::read('ai.banned_phrases', '')))
            ->map(fn ($p) => mb_strtolower(trim($p)))->filter()->unique()->values()->all();
    }

    /** The text template that applies to this product, if any. */
    public function template(Product $product): ?TextTemplate
    {
        $icecat = $product->ean ? IcecatSheet::query()->where('ean', $product->ean)->first()?->read() : null;

        return TextTemplate::for($product, $icecat);
    }

    /** Everything the model may use, as plain text. */
    public function input(Product $product): string
    {
        $icecat = $product->ean ? IcecatSheet::query()->where('ean', $product->ean)->first()?->read() : null;
        $categories = WooCategory::query()->whereIn('woo_id', $product->categories ?? [])->pluck('path')->implode('; ');

        $lines = array_filter([
            'Productnaam: '.$product->name,
            $product->brand ? 'Merk: '.$product->brand : null,
            $product->sku ? 'Artikelnummer: '.$product->sku : null,
            $categories ? 'Categorie in de webshop: '.$categories : null,
            $icecat?->category() ? 'Categorie (Icecat): '.$icecat->category() : null,
            $icecat?->longDescription() ? 'Omschrijving fabrikant: '.$icecat->longDescription() : null,
            $icecat?->shortDescription() ? 'Korte omschrijving fabrikant: '.$icecat->shortDescription() : null,
            $icecat && $icecat->bulletPoints() ? "Kenmerken:\n- ".implode("\n- ", $icecat->bulletPoints()) : null,
            ($product->manufacturer_url ?? $icecat?->manufacturerUrl()) ? 'Fabrikant-URL: '.($product->manufacturer_url ?? $icecat->manufacturerUrl()) : null,
            $product->manufacturer_text ? "Tekst van de productpagina van de fabrikant (gebruik alleen feiten over dit model):\n".$product->manufacturer_text : null,
        ]);

        // What the distributors say about it (TD Synnex has a long description of up to 1,000 characters).
        $supplierInfo = $product->ean
            ? SupplierItem::query()->with('supplier:id,name')->where('ean', $product->ean)->where('is_listed', true)->get()
            : collect();

        foreach ($supplierInfo->pluck('long_description')->merge($supplierInfo->pluck('description'))->filter()->unique()->take(3) as $text) {
            $lines[] = 'Omschrijving distributeur: '.str($text)->limit(1000);
        }

        if ($category = $supplierInfo->pluck('category')->filter()->first()) {
            $lines[] = 'Categorie (distributeur): '.$category;
        }

        if ($weight = $supplierInfo->pluck('weight_kg')->filter()->first()) {
            $lines[] = 'Gewicht (distributeur): '.rtrim(rtrim(number_format((float) $weight, 2, ',', ''), '0'), ',').' kg';
        }

        $specs = collect($product->specifications ?? [])
            ->map(fn ($a) => ($a['name'] ?? '').': '.implode(', ', (array) ($a['options'] ?? [])))
            ->filter(fn ($line) => ! str_starts_with(mb_strtolower($line), 'ean'));

        if ($specs->isEmpty() && $icecat) {
            $specs = collect($icecat->features())->take(60)->map(fn ($v, $n) => "{$n}: {$v}")->values();
        }

        if ($specs->isNotEmpty()) {
            $lines[] = "Specificaties:\n- ".$specs->implode("\n- ");
        }

        if (! $icecat && filled($product->description)) {
            $lines[] = 'Huidige omschrijving (herschrijven): '.trim(strip_tags($product->description));
        }

        return implode("\n\n", $lines);
    }

    private static function cleanHtml(string $html): string
    {
        return SafeHtml::clean($html, ['h2', 'h3', 'p', 'ul', 'li', 'strong', 'a']);
    }

    private static function plain(mixed $value, int $max): ?string
    {
        $text = trim(strip_tags((string) $value));

        return $text !== '' ? mb_substr($text, 0, $max) : null;
    }
}
