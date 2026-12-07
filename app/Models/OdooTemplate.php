<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A product template in Odoo (read-only copy). */
class OdooTemplate extends Model
{
    protected $guarded = [];

    /** What the Odoo report checks. */
    public const FINDINGS = [
        'no_category' => 'Geen categorie',
        'code_as_name' => 'EAN of modelnummer als naam',
        'naming' => 'Afwijkende schrijfwijze',
        'no_barcode' => 'Variant zonder barcode',
        'duplicate_barcode' => 'Dubbele barcode',
        'duplicate_product' => 'Product staat dubbel in Odoo',
        'series_price' => 'Serieprijs niet 0',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'findings' => 'array',
            'odoo_created_at' => 'datetime',
            'odoo_updated_at' => 'datetime',
            'findings_since' => 'datetime',
            'fetched_at' => 'datetime',
            'list_price' => 'decimal:2',
        ];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(OdooVariant::class, 'odoo_template_id', 'odoo_id');
    }

    public static function odooUrl(int $odooId): ?string
    {
        $url = rtrim((string) Setting::read('odoo.url'), '/');

        return $url ? "{$url}/odoo/product.template/{$odooId}" : null;
    }
}
