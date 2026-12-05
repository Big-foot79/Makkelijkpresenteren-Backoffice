<?php

namespace App\Models;

use App\Enrichment\SeoCheck;
use App\Models\Concerns\RecordsChanges;
use App\Suppliers\StockAvailability;
use App\Support\Brands;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A product the backoffice owns. Linked to WooCommerce by woo_id and to supplier articles by EAN.
 * Price and availability are decided here and pushed to the shop by ShopSync.
 */
class Product extends Model
{
    use RecordsChanges;

    protected $guarded = [];

    /** Why a shop product is linked without EAN. Such products keep the availability "Leverbaar". */
    public const NO_EAN_REASONS = [
        'bundle' => 'Samengesteld product',
        'brand_without_ean' => 'Merk zonder EAN',
        'phase_out' => 'Uitfaseren',
    ];

    /** Sync bookkeeping and the daily availability are no product changes worth a history line. */
    protected array $changeHistoryAlsoHidden = ['woo_synced_state', 'woo_synced_at', 'availability', 'availability_date', 'availability_updated_at', 'unavailable_since', 'seo_score', 'seo_checks', 'supplier_eans', 'margin_check', 'margin_low_since'];

    /** Content fields: a change makes the content a concept again until it is published. */
    public const CONTENT_FIELDS = ['name', 'short_description', 'description', 'images', 'specifications', 'categories', 'seo_title', 'seo_description', 'focus_keyword', 'upsell_ids'];

    public const CONTENT_STATUSES = [
        'concept' => 'Concept',
        'published' => 'Gepubliceerd',
    ];

    public const STATUSES = [
        'publish' => 'Gepubliceerd',
        'draft' => 'Concept',
        'pending' => 'Ter beoordeling',
        'private' => 'Privé',
    ];

    protected function casts(): array
    {
        return [
            'webshop_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'availability_date' => 'date',
            'availability_updated_at' => 'datetime',
            'woo_synced_state' => 'array',
            'woo_synced_at' => 'datetime',
            'images' => 'array',
            'specifications' => 'array',
            'categories' => 'array',
            'content_published_at' => 'datetime',
            'applications' => 'array',
            'lifecycle_changed_at' => 'datetime',
            'unavailable_since' => 'date',
            'phase_out_proposed_at' => 'datetime',
            'margin_check' => 'array',
            'margin_low_since' => 'datetime',
            'upsell_ids' => 'array',
            'seo_checks' => 'array',
            'supplier_eans' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $product) {
            if ($product->isDirty('brand')) {
                $product->brand = Brands::canonical($product->brand);
            }

            // Edited content waits for "Publiceren"; taking it over from the shop sets the status itself.
            if ($product->exists && $product->isDirty(self::CONTENT_FIELDS) && ! $product->isDirty('content_status')) {
                $product->content_status = 'concept';
            }

            // The SEO indication follows the texts it is based on.
            if (! $product->exists || $product->isDirty(SeoCheck::FIELDS)) {
                app(SeoCheck::class)->store($product);
            }
        });
    }

    public function wooProduct(): HasOne
    {
        return $this->hasOne(WooProduct::class);
    }

    /** The Odoo variants with this product's barcode (read-only copy of Odoo). */
    public function odooVariants(): HasMany
    {
        return $this->hasMany(OdooVariant::class);
    }

    public function successor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'successor_id');
    }

    public function advices(): BelongsToMany
    {
        return $this->belongsToMany(Advice::class);
    }

    /** All EANs of this product: its own, and those under which distributors list it (same part number and brand). */
    public function matchEans(): array
    {
        return array_values(array_unique(array_filter([$this->ean, ...($this->supplier_eans ?? [])])));
    }

    public function bidLines(): HasMany
    {
        return $this->hasMany(BidLine::class);
    }

    public function contentProposals(): HasMany
    {
        return $this->hasMany(ContentProposal::class);
    }

    /** Mount proposals for this display. */
    public function mountSuggestions(): HasMany
    {
        return $this->hasMany(MountSuggestion::class, 'display_id');
    }

    public function supplierItems(): HasMany
    {
        return $this->hasMany(SupplierItem::class, 'ean', 'ean')->where('is_listed', true);
    }

    public function availabilityLabel(): ?string
    {
        return $this->availability ? StockAvailability::STATUS_LABELS[$this->availability] ?? $this->availability : null;
    }

    /** The cheapest listed supplier article with the same EAN. */
    public function lowestPurchase(): ?SupplierItem
    {
        return $this->ean
            ? SupplierItem::query()->with('supplier:id,name')->where('ean', $this->ean)->where('is_listed', true)
                ->whereNotNull('net_price')->orderBy('net_price')->first()
            : null;
    }
}
