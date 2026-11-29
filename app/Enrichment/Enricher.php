<?php

namespace App\Enrichment;

use App\Models\AttributeMapping;
use App\Models\JobRun;
use App\Models\Product;

/**
 * Fills a product's content from its Icecat sheet. The result is a concept: nothing reaches the shop
 * before "Publiceren". By default only empty fields are filled, so own content is never lost.
 */
class Enricher
{
    public const PARTS = [
        'texts' => 'Naam en teksten',
        'images' => 'Afbeeldingen',
        'specifications' => 'Specificaties',
    ];

    public function __construct(private readonly Icecat $icecat) {}

    /**
     * @param  list<string>  $parts  keys of PARTS
     * @param  bool  $replace  true = also overwrite fields that already have content
     */
    public function enrich(Product $product, JobRun $run, array $parts = ['texts', 'images', 'specifications'], bool $replace = false, bool $refresh = false): string
    {
        if (! $product->ean) {
            return 'Geen EAN: niets op te zoeken bij Icecat';
        }

        $sheet = $this->icecat->sheet($product->ean, $refresh);
        $data = $sheet->read();

        if (! $data) {
            if ($sheet->status === 'error') {
                $run->warning("Icecat: {$sheet->message}");
            }

            return match ($sheet->status) {
                'not_found' => 'Niet gevonden bij Icecat',
                'full_only' => 'Alleen in Full Icecat (betaald): dit merk zit niet in Open Icecat',
                default => 'Icecat gaf een fout: '.$sheet->message,
            };
        }

        $changes = [];
        $fill = function (string $field, $value) use (&$changes, $product, $replace) {
            if ($value !== null && $value !== [] && ($replace || blank($product->{$field}))) {
                $changes[$field] = $value;
            }
        };

        if (in_array('texts', $parts, true)) {
            // A product not in the shop yet has the supplier's description as a stand-in name: Icecat's
            // title replaces it. A shop product keeps its name unless replacing.
            if ($data->title() && (! $product->woo_id || $replace)) {
                $changes['name'] = $data->title();
            }

            $fill('short_description', self::paragraph($data->shortDescription()));
            $fill('description', self::description($data));
        }

        if (in_array('images', $parts, true)) {
            $fill('images', array_map(fn ($url) => ['src' => $url], $data->images()));
        }

        // Specifications are merged: missing attributes are added, existing ones stay (unless replacing).
        if (in_array('specifications', $parts, true)) {
            $specifications = $this->specifications($data, $product, $replace);

            if ($specifications !== [] && $specifications !== ($product->specifications ?? [])) {
                $changes['specifications'] = $specifications;
            }
        }

        if ($changes === []) {
            return 'Icecat gevonden, maar alle velden hadden al inhoud';
        }

        $product->fill($changes + ['content_status' => 'concept'])->save();
        $labels = ['name' => 'naam', 'short_description' => 'korte omschrijving', 'description' => 'omschrijving', 'images' => 'afbeeldingen', 'specifications' => 'specificaties'];
        $summary = 'Uit Icecat: '.collect(array_keys($changes))->map(fn ($f) => $labels[$f] ?? $f)->implode(', ');
        $run->info($summary);

        return $summary;
    }

    /**
     * The mapped attributes. With $replace = false, attributes the product already has stay as they
     * are and only missing ones are added.
     *
     * @return list<array{id: int, name: string, options: list<string>, visible: bool}>
     */
    public function specifications(IcecatData $data, Product $product, bool $replace = false): array
    {
        $current = $replace ? [] : ($product->specifications ?? []);
        $have = array_map(fn ($a) => mb_strtolower($a['name'] ?? ''), $current);
        $added = [];

        foreach (AttributeMapping::query()->orderBy('sort')->get() as $mapping) {
            if (in_array(mb_strtolower($mapping->attribute), $have, true)) {
                continue;
            }

            $values = [];

            foreach ($mapping->features as $name) {
                if (($value = $data->feature($name)) !== null) {
                    $values[$name] = $value;

                    if (! $mapping->combine) {
                        break;
                    }
                }
            }

            if ($values === []) {
                continue;
            }

            $value = $mapping->combine && count($values) > 1
                ? collect($values)->map(fn ($v, $n) => "{$n}: {$v}")->implode(' | ')
                : reset($values);

            $added[] = ['id' => 0, 'name' => $mapping->attribute, 'options' => [$value], 'visible' => true];
        }

        if ($product->ean && ! in_array('ean nummer', $have, true)) {
            $added[] = ['id' => 0, 'name' => 'EAN nummer', 'options' => [$product->ean], 'visible' => true];
        }

        return $added === [] && ! $replace ? [] : array_values(array_merge($current, $added));
    }

    private static function paragraph(?string $text): ?string
    {
        return $text ? '<p>'.e($text).'</p>' : null;
    }

    /** Icecat's long description with the bullet points, as simple HTML (the AI text replaces it in 4c). */
    private static function description(IcecatData $data): ?string
    {
        $html = self::paragraph($data->longDescription()) ?? '';

        if ($bullets = $data->bulletPoints()) {
            $html .= '<ul>'.collect($bullets)->map(fn ($b) => '<li>'.e($b).'</li>')->implode('').'</ul>';
        }

        return $html !== '' ? $html : null;
    }
}
