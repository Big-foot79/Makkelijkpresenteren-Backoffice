<?php

namespace App\Models;

use App\Models\Concerns\RecordsChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A brand we sell often, shown as a quick tab above the supplier articles.
 * Matching is case-insensitive, because suppliers spell brands differently (IIYAMA / Iiyama).
 */
class FavoriteBrand extends Model
{
    use RecordsChanges;

    protected $guarded = [];

    /** Limits a supplier_items query to this brand, whatever the capitalisation. */
    public static function applyTo(Builder $query, string $brand): Builder
    {
        return $query->whereRaw('lower(supplier_items.brand) = ?', [mb_strtolower($brand)]);
    }

    public static function isFavorite(?string $brand): bool
    {
        return filled($brand) && static::whereRaw('lower(name) = ?', [mb_strtolower($brand)])->exists();
    }

    /**
     * Distinct brand names from the supplier catalogues, for pickers.
     *
     * @return array<string, string>
     */
    public static function knownBrands(?string $search = null, int $limit = 50): array
    {
        return SupplierItem::query()
            ->whereNotNull('brand')
            ->where('is_listed', true)
            ->when($search, fn (Builder $q) => $q->where('brand', 'like', $search.'%'))
            ->distinct()
            ->orderBy('brand')
            ->limit($limit)
            ->pluck('brand', 'brand')
            ->all();
    }

    /**
     * For a brand picker: the brands the backoffice knows (distributor catalogues, price lists and brand
     * agreements), plus what was typed, so a brand no distributor carries (Q-SYS) can be chosen too.
     *
     * @return array<string, string>
     */
    public static function brandOptions(?string $search = null): array
    {
        $own = PriceList::query()->whereNotNull('brand')->pluck('brand')
            ->merge(BrandTerm::query()->pluck('brand'))
            ->filter(fn ($b) => ! $search || str_starts_with(mb_strtolower($b), mb_strtolower($search)))
            ->mapWithKeys(fn ($b) => [$b => $b]);

        $options = $own->union(self::knownBrands($search))->sortKeys()->all();
        $search = trim((string) $search);

        $exists = collect($options)->keys()->contains(fn ($b) => mb_strtolower($b) === mb_strtolower($search));
        if ($search !== '' && ! $exists) {
            $options = [$search => "{$search} (nieuw merk)"] + $options;
        }

        return $options;
    }
}
