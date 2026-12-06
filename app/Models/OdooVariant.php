<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product variant in Odoo (read-only copy), linked to a backoffice product on barcode. */
class OdooVariant extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'sales_price' => 'decimal:2',
            'expected_cost' => 'decimal:2',
            'advice_price' => 'decimal:2',
            'cost_differs' => 'boolean',
            'fetched_at' => 'datetime',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(OdooTemplate::class, 'odoo_template_id', 'odoo_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
