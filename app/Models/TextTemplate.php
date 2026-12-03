<?php

namespace App\Models;

use App\Enrichment\IcecatData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Text structure per category. Which one applies to a product:
 * 1. a template linked to one of its shop categories or a parent of it; the deepest link wins;
 * 2. otherwise the first template (in order) with a word that appears in the Icecat or distributor
 *    category or the shop category path. For new products that are not in a shop category yet.
 */
class TextTemplate extends Model
{
    use Concerns\RecordsChanges;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['category_ids' => 'array', 'keywords' => 'array', 'is_active' => 'boolean'];
    }

    public static function for(Product $product, ?IcecatData $icecat = null): ?self
    {
        $templates = self::query()->where('is_active', true)->orderBy('sort')->get();

        if ($templates->isEmpty()) {
            return null;
        }

        $categories = WooCategory::query()->whereIn('woo_id', $product->categories ?? [])->get(['woo_id', 'parent_woo_id', 'path']);

        // 1. Linked category, including parents; the deeper the link, the more specific.
        $parents = WooCategory::query()->pluck('parent_woo_id', 'woo_id')->all();
        $best = null;
        $bestDepth = -1;

        foreach ($categories as $category) {
            foreach (self::lineage($category->woo_id, $parents) as $depth => $wooId) {
                foreach ($templates as $template) {
                    if (in_array($wooId, $template->category_ids ?? []) && $depth > $bestDepth) {
                        [$best, $bestDepth] = [$template, $depth];
                    }
                }
            }
        }

        if ($best) {
            return $best;
        }

        // 2. Words in the category texts (not the product name: "scherm" is also in "projectiescherm").
        $haystack = mb_strtolower(collect([
            $categories->pluck('path')->implode(' '),
            $icecat?->category(),
            $product->ean ? SupplierItem::query()->where('ean', $product->ean)->whereNotNull('category')->pluck('category')->implode(' ') : null,
        ])->filter()->implode(' '));

        if ($haystack === '') {
            return null;
        }

        return $templates->first(fn (self $t) => collect($t->keywords ?? [])->contains(fn ($w) => $w !== '' && str_contains($haystack, mb_strtolower($w))));
    }

    /** @return array<int, int> depth => woo id, from the root down to this category */
    private static function lineage(int $id, array $parents): array
    {
        $chain = [];

        while ($id && ! in_array($id, $chain) && count($chain) < 10) {
            $chain[] = $id;
            $id = $parents[$id] ?? null;
        }

        return array_reverse($chain);
    }

    /** @return Collection<int, string> */
    public function categoryPaths(): Collection
    {
        return WooCategory::query()->whereIn('woo_id', $this->category_ids ?? [])->orderBy('path')->pluck('path');
    }
}
