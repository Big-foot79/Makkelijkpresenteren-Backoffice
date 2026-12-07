<?php

namespace App\Odoo;

use App\Models\PriceList;
use App\Models\PriceListItem;
use Illuminate\Support\Collection;

/**
 * Recognises Odoo variants without barcode in a brand's price list by model number. Odoo names are
 * short ("Q-SYS - CX-Q Series Amplifiers - (2K4)", "QSC - AD-P - (P4T, Zwart)"); the list has the full
 * model ("CX-Q 2K4", "AD-P4T-BK"). Only an exact match on the normalised model counts, most specific first.
 */
class ModelMatcher
{
    /** Other names a brand goes by in Odoo. */
    public const ALIASES = ['Q-SYS' => ['QSC', 'QSYS', 'Q-SYS']];

    /** Colour words in Odoo and how model numbers write them (Q-SYS: -BK/-WH, AUDAC: /B and /W). */
    private const COLOURS = ['zwart' => ['BK', 'B'], 'black' => ['BK', 'B'], 'wit' => ['WH', 'W'], 'white' => ['WH', 'W']];

    /** @var Collection<string, array{brand: string, items: Collection<string, PriceListItem>}> */
    private Collection $lists;

    public function __construct()
    {
        $this->lists = PriceList::query()->whereNotNull('brand')->where('status', 'imported')
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', today()))
            ->orderByDesc('valid_from')->orderByDesc('imported_at')
            ->get()->unique('brand')
            ->mapWithKeys(fn (PriceList $l) => [$l->brand => [
                'brand' => $l->brand,
                'items' => $l->items()->whereNotNull('mpn')->get()->keyBy(fn (PriceListItem $i) => self::normalise($i->mpn)),
            ]]);
    }

    public static function normalise(?string $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $value));
    }

    /** A list price this far from the price in Odoo means it is probably another product (a mount, not the speaker). */
    public const PRICE_TOLERANCE = 0.35;

    /** @return array{brand: string, item: PriceListItem}|null */
    public function match(string $templateName, string $variantName, ?float $odooPrice = null): ?array
    {
        $hit = $this->find($templateName, $variantName);

        if ($hit && $odooPrice > 0 && $hit['item']->msrp > 0 && abs($odooPrice - (float) $hit['item']->msrp) > (float) $hit['item']->msrp * self::PRICE_TOLERANCE) {
            return null;
        }

        return $hit;
    }

    /** @return array{brand: string, item: PriceListItem}|null */
    private function find(string $templateName, string $variantName): ?array
    {
        foreach ($this->lists as $brand => $list) {
            if (! $this->isBrand($templateName, $brand)) {
                continue;
            }

            // The most specific key that is in the list (with colour before without).
            foreach (self::keys($templateName, $variantName, $brand) as $key) {
                if ($item = $list['items']->get($key)) {
                    return ['brand' => $brand, 'item' => $item];
                }

                // No colour in Odoo, but the model only exists in one colour (AD-C4T-ZB-WH).
                $coloured = collect(['BK', 'WH'])->map(fn ($c) => $list['items']->get($key.$c))->filter();
                if ($coloured->count() === 1) {
                    return ['brand' => $brand, 'item' => $coloured->first()];
                }
            }
        }

        return null;
    }

    private function isBrand(string $templateName, string $brand): bool
    {
        $name = self::normalise($templateName);

        return collect(self::ALIASES[$brand] ?? [$brand])->contains(fn ($alias) => str_starts_with($name, self::normalise($alias)));
    }

    /** @return list<string> normalised candidate model numbers, most specific first */
    public static function keys(string $templateName, string $variantName, string $brand): array
    {
        // Values in the last parentheses: "(PL-DC24, Zwart)" → model PL-DC24, colour BK.
        $values = preg_match('/\(([^()]*)\)\s*$/', $variantName, $m) ? array_map('trim', explode(',', $m[1])) : [];
        $colours = collect($values)->map(fn ($v) => self::COLOURS[mb_strtolower($v)] ?? null)->filter()->first() ?? [];
        $model = collect($values)->first(fn ($v) => ! isset(self::COLOURS[mb_strtolower($v)]));

        // The template without brand: "CX-Q Series Amplifiers -" → series word CX-Q, prefix CX.
        $rest = trim(preg_replace('/^('.implode('|', array_map(fn ($a) => preg_quote($a, '/'), self::ALIASES[$brand] ?? [$brand])).')\b\s*-?\s*/i', '', $templateName), ' -');
        $segment = trim(explode(' - ', $rest)[0]);
        $word = strtok($segment, ' ') ?: '';
        $prefix = str_contains($word, '-') ? strtok($word, '-') : '';

        $bases = $model !== null
            ? [$model, $word.' '.$model, $prefix ? $prefix.' '.$model : null]
            // Only a colour in parentheses ("Audac - VEXO115 LUIDSPREKER - (Zwart)"): the model is the first word.
            : array_merge($colours !== [] && preg_match('/\d/', $word) ? [$word] : [], [$segment, $rest]);

        // An accessory named in the template: "Yoke Mount" is -YM in the list (PL-DC24-YM-BK).
        if (preg_match('/yoke[\s-]*mount/i', $templateName)) {
            $bases = array_map(fn ($b) => $b ? $b.'YM' : null, $bases);
        }

        $keys = [];
        foreach (array_filter($bases) as $base) {
            foreach ($colours as $colour) {
                $keys[] = self::normalise($base.$colour);
            }
            $keys[] = self::normalise($base);
        }

        return array_values(array_unique(array_filter($keys)));
    }
}
