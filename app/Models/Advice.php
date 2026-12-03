<?php

namespace App\Models;

use App\Enrichment\ApplicationAdvisor;
use App\Support\SafeHtml;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * "Ons advies": why we recommend a product for a purpose, in our own words. Written by a person, per
 * series and purpose (one advice on many products) or for one product. The AI never writes it.
 */
class Advice extends Model
{
    use Concerns\RecordsChanges;

    protected $table = 'advices';

    protected $guarded = [];

    /** Questions that help to write a real advice (shown in the form). */
    public const QUESTIONS = [
        'Waarvoor zetten jullie dit in, en bij wat voor klant?',
        'Waarom kies je juist deze en niet een alternatief?',
        'Wat valt op bij de installatie of in het gebruik?',
        'Waarvoor zou je hem níet adviseren, en wat dan wel?',
    ];

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class);
    }

    protected static function booted(): void
    {
        static::saving(function (self $advice) {
            $advice->body = SafeHtml::clean((string) $advice->body, ['p', 'br', 'strong', 'em', 'ul', 'ol', 'li']);
        });

        // Products whose advice changes get new content: they become concepts, published with the rest.
        static::saved(fn (self $advice) => $advice->wasChanged(['body', 'application', 'author_name', 'author_role'])
            ? self::touchProducts($advice->products()->pluck('products.id')->all()) : null);
        static::deleting(fn (self $advice) => self::touchProducts($advice->products()->pluck('products.id')->all()));
    }

    /** Plain text as typed (empty line = new paragraph, "- " = bullet) to the HTML the shop gets. */
    public static function toHtml(?string $text): string
    {
        $blocks = preg_split('/\R\s*\R/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY);

        return collect($blocks)->map(function (string $block) {
            $lines = array_map('trim', preg_split('/\R/u', trim($block)));

            if (collect($lines)->every(fn ($l) => preg_match('/^[-*•]\s+/u', $l))) {
                return '<ul>'.collect($lines)->map(fn ($l) => '<li>'.e(preg_replace('/^[-*•]\s+/u', '', $l)).'</li>')->implode('').'</ul>';
            }

            return '<p>'.implode('<br>', array_map('e', $lines)).'</p>';
        })->implode('');
    }

    /** The stored HTML back to the text in the form. */
    public static function toText(?string $html): string
    {
        $html = preg_replace(['/<li>/i', '/<\/li>/i', '/<br\s*\/?>/i', '/<\/(p|ul|ol)>/i'], ['- ', "\n", "\n", "\n\n"], (string) $html);

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    public function heading(): string
    {
        $purpose = ApplicationAdvisor::APPLICATIONS[$this->application] ?? null;

        return $purpose ? 'Ons advies voor '.mb_strtolower($purpose) : 'Ons advies';
    }

    /** @param  list<int>  $productIds */
    public static function touchProducts(array $productIds): void
    {
        if ($productIds !== []) {
            Product::query()->whereIn('id', $productIds)->where('content_status', 'published')->update(['content_status' => 'concept']);
        }
    }

    /**
     * What the shop gets in _mp_advice: the advices of a product, the most specific (fewest products)
     * first. Rendered by the bridge plugin.
     *
     * @return list<array{heading: string, body: string, author: ?string, role: ?string}>
     */
    public static function forShop(Product $product): array
    {
        return $product->advices()->withCount('products')->orderBy('products_count')->orderBy('advices.id')->get()
            ->map(fn (self $a) => ['heading' => $a->heading(), 'body' => $a->body, 'author' => $a->author_name, 'role' => $a->author_role])
            ->all();
    }
}
