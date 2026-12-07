<?php

namespace App\Odoo;

use App\Models\OdooVariant;
use Illuminate\Support\Collection;

/**
 * Is an article perhaps already in Odoo, without the backoffice knowing it by barcode? Many Odoo products
 * have no barcode ("Audac - BASSO118 - (OB)"). Looks for the model number, or its base without the
 * colour/version suffix (BASSO118/B → BASSO118), in the names of Odoo products of the same brand.
 */
class OdooLookup
{
    /** @return Collection<int, OdooVariant> */
    public static function byBarcode(?string $ean): Collection
    {
        return $ean ? OdooVariant::query()->where('barcode', $ean)->get() : collect();
    }

    /** @return Collection<int, OdooVariant> possible matches by name, without a barcode of their own or with another one */
    public static function byName(?string $brand, ?string $model): Collection
    {
        $model = trim((string) $model);
        $base = preg_replace('/[\/\-_. ](B|W|BK|WH|OB|BLACK|WHITE)$/i', '', $model);

        if (mb_strlen(ModelMatcher::normalise($base)) < 4) {
            return collect();
        }

        $needle = ModelMatcher::normalise($base);
        $brandKeys = collect(ModelMatcher::ALIASES[$brand] ?? array_filter([$brand]))->map(fn ($b) => ModelMatcher::normalise($b))->filter();

        return OdooVariant::query()
            ->with('template:odoo_id,name')
            ->where(fn ($q) => $q->where('name', 'like', '%'.$base.'%')->orWhere('name', 'like', '%'.str_replace(['/', '-'], ' ', $base).'%')->orWhere('name', 'like', '%'.$needle.'%'))
            ->get()
            ->filter(fn (OdooVariant $v) => $brandKeys->isEmpty() || $brandKeys->contains(fn ($b) => str_contains(ModelMatcher::normalise($v->template?->name ?? $v->name), $b)))
            // A product with its own (other) barcode is another product (BASSO112/OB next to BASSO112/B).
            ->filter(fn (OdooVariant $v) => $v->barcode === null)
            ->values();
    }

    /** "ja" (barcode), "mogelijk" (name), or null. */
    public static function status(?string $ean, ?string $brand, ?string $model): ?string
    {
        return match (true) {
            self::byBarcode($ean)->isNotEmpty() => 'ja',
            self::byName($brand, $model)->isNotEmpty() => 'mogelijk',
            default => null,
        };
    }
}
