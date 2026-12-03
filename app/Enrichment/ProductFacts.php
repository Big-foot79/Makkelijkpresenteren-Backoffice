<?php

namespace App\Enrichment;

use App\Models\IcecatSheet;
use App\Models\Product;
use App\Models\SupplierItem;
use App\Models\WooCategory;

/**
 * The measurable facts of a product for mount advice and "Geschikt voor", read from its own
 * specifications and its Icecat sheet (by feature name, case-insensitive), with the distributor's
 * weight as fallback. Every value is parsed from text such as "400 x 400 mm", "12,6 kg", "127 cm (50")".
 */
class ProductFacts
{
    /** @var array<string, string> lower-case feature name => value */
    private array $features = [];

    private ?string $category = null;

    public function __construct(public readonly Product $product)
    {
        $icecat = $product->ean ? IcecatSheet::query()->where('ean', $product->ean)->first()?->read() : null;

        foreach ($icecat?->features() ?? [] as $name => $value) {
            $this->features[mb_strtolower($name)] = $value;
        }

        // The product's own specifications win over Icecat (someone may have corrected them).
        foreach ($product->specifications ?? [] as $spec) {
            $this->features[mb_strtolower((string) ($spec['name'] ?? ''))] = implode(', ', (array) ($spec['options'] ?? []));
        }

        $this->category = mb_strtolower(trim(($icecat?->category() ?? '').' '.$this->shopCategoryNames()));
    }

    /** First feature whose name contains one of the words. */
    public function find(string ...$words): ?string
    {
        foreach ($words as $word) {
            foreach ($this->features as $name => $value) {
                if (str_contains($name, mb_strtolower($word))) {
                    return $value;
                }
            }
        }

        return null;
    }

    public function has(string ...$words): bool
    {
        return $this->find(...$words) !== null;
    }

    public function category(): string
    {
        return $this->category ?? '';
    }

    public function text(): string
    {
        return mb_strtolower($this->product->name.' '.strip_tags((string) $this->product->description).' '.implode(' ', $this->features));
    }

    // ---------------------------------------------------------------- displays

    /** @return list<array{0: int, 1: int}> VESA patterns in mm */
    public function vesaPatterns(): array
    {
        return self::patterns($this->find('vesa maat', 'paneelmontage-interface', 'vesa'));
    }

    public function weightKg(): ?float
    {
        $kg = self::kg($this->find('gewicht (zonder voet)', 'gewicht zonder voet', 'gewicht'));

        if ($kg === null && $this->product->ean) {
            $supplier = SupplierItem::query()->where('ean', $this->product->ean)->whereNotNull('weight_kg')->value('weight_kg');
            $kg = $supplier !== null ? (float) $supplier : null;
        }

        return $kg;
    }

    public function diagonalInch(): ?float
    {
        return self::inch($this->find('beeldschermdiagonaal', 'beelddiagonaal', 'schermdiagonaal'));
    }

    public function isDisplay(): bool
    {
        return ! $this->isMount() && $this->diagonalInch() !== null && $this->vesaPatterns() !== [];
    }

    // ---------------------------------------------------------------- mounts

    public function isMount(): bool
    {
        foreach (['beugel', 'bevestiging', 'montage', 'mount', 'trolley', 'vloerstand', 'plafond', 'standaard voor', 'tv-standaard'] as $word) {
            if (str_contains($this->category(), $word)) {
                return true;
            }
        }

        return $this->maxLoadKg() !== null && $this->has('vesa', 'paneelmontage');
    }

    public function maxLoadKg(): ?float
    {
        return self::kg($this->find('maximale belasting', 'max. belasting', 'gewichtscapaciteit', 'draagvermogen', 'maximaal gewicht'));
    }

    /** @return array{min: ?array, max: ?array, list: list<array{0: int, 1: int}>} */
    public function mountVesa(): array
    {
        $list = self::patterns($this->find('paneelmontage-interface', 'vesa maat', 'compatibele vesa'));
        $min = self::patterns($this->find('minimale vesa', 'min. vesa', 'vesa-montage (min'))[0] ?? null;
        $max = self::patterns($this->find('maximale vesa', 'max. vesa', 'vesa-montage (max'))[0] ?? null;

        if ($list !== [] && ! $max) {
            $max = [max(array_column($list, 0)), max(array_column($list, 1))];
            $min ??= [min(array_column($list, 0)), min(array_column($list, 1))];
        }

        return ['min' => $min, 'max' => $max, 'list' => $list];
    }

    /** @return array{0: ?float, 1: ?float} screen size range in inch */
    public function sizeRange(): array
    {
        $min = self::inch($this->find('minimale schermgrootte', 'min. schermgrootte', 'minimale beeldschermgrootte'));
        $max = self::inch($this->find('maximale schermgrootte', 'max. schermgrootte', 'maximale beeldschermgrootte'));

        if ($min === null && $max === null && ($range = $this->find('schermgrootte', 'compatibele schermgrootte'))) {
            preg_match_all('/(\d{2,3}(?:[.,]\d)?)\s*(?:"|″|inch|\'\')/u', $range, $m);
            $values = array_map(fn ($v) => (float) str_replace(',', '.', $v), $m[1] ?? []);
            [$min, $max] = $values !== [] ? [min($values), max($values)] : [null, null];
        }

        return [$min, $max];
    }

    // ---------------------------------------------------------------- parsing

    /** "100 x 100, 200 x 200 mm" -> [[100, 100], [200, 200]] */
    public static function patterns(?string $text): array
    {
        preg_match_all('/(\d{2,4})\s*[x×X]\s*(\d{2,4})/u', (string) $text, $m, PREG_SET_ORDER);

        return array_values(array_unique(array_map(fn ($p) => [(int) $p[1], (int) $p[2]], $m), SORT_REGULAR));
    }

    /** "12,6 kg" -> 12.6; "800 g" -> 0.8 */
    public static function kg(?string $text): ?float
    {
        if (! preg_match('/(\d+(?:[.,]\d+)?)\s*(kg|g)\b/iu', (string) $text, $m)) {
            return null;
        }

        $value = (float) str_replace(',', '.', $m[1]);

        return strtolower($m[2]) === 'g' ? $value / 1000 : $value;
    }

    /** '127 cm (50")' -> 50.0; '50"' -> 50.0; '190,5 cm' -> 75.0 */
    public static function inch(?string $text): ?float
    {
        $text = (string) $text;

        if (preg_match('/(\d{1,3}(?:[.,]\d)?)\s*(?:"|″|inch|\'\')/u', $text, $m)) {
            return (float) str_replace(',', '.', $m[1]);
        }

        if (preg_match('/(\d{2,3}(?:[.,]\d)?)\s*cm/u', $text, $m)) {
            return round((float) str_replace(',', '.', $m[1]) / 2.54);
        }

        return null;
    }

    private function shopCategoryNames(): string
    {
        return WooCategory::query()->whereIn('woo_id', $this->product->categories ?? [])->pluck('path')->implode(' ');
    }
}
