<?php

namespace App\Models;

use App\Models\Concerns\RecordsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product chosen with "Naar Odoo": the proposal, and what happened when it was written. */
class OdooExport extends Model
{
    use RecordsChanges;

    protected $guarded = [];

    public const STATUSES = [
        'draft' => 'Voorstel',
        'ready' => 'Klaar om te schrijven',
        'done' => 'In Odoo',
        'failed' => 'Mislukt',
    ];

    public const ACTIONS = [
        'new' => 'Nieuw product',
        'variant' => 'Uitvoering in serie',
        'prices' => 'Bestaat al: prijzen bijwerken',
    ];

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'sales_price' => 'decimal:2',
            'written_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplierItem(): BelongsTo
    {
        return $this->belongsTo(SupplierItem::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(OdooTemplate::class, 'odoo_template_id', 'odoo_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(OdooCategory::class, 'odoo_category_id', 'odoo_id');
    }

    /** The Odoo variant with this EAN, when the product is already in Odoo. */
    public function existingVariant(): ?OdooVariant
    {
        return match (true) {
            filled($this->ean) => OdooVariant::query()->where('barcode', $this->ean)->first(),
            $this->odoo_variant_id !== null => OdooVariant::query()->where('odoo_id', $this->odoo_variant_id)->first(),
            default => null,
        };
    }

    /** What writing will do: update prices of an existing product, add a variant to a series, or create a product. */
    public function plannedAction(): string
    {
        return match (true) {
            $this->existingVariant() !== null => 'prices',
            $this->odoo_template_id !== null || filled($this->series) => 'variant',
            default => 'new',
        };
    }

    /** The template name in the house style "Merk - Serie/Type - extra -". */
    public function templateName(): string
    {
        if ($this->odoo_template_id && $this->template) {
            return $this->template->name;
        }

        if (blank($this->ean) && ($variant = $this->existingVariant())) {
            return $variant->name;
        }

        $parts = array_filter([$this->brand, filled($this->series) ? $this->series : $this->model, $this->extra], 'filled');

        return implode(' - ', $parts).' -';
    }

    /** As Odoo will show it, e.g. "Sony - BZ35L Series - (85BZ35P)". */
    public function displayName(): string
    {
        return $this->plannedAction() === 'variant' ? $this->templateName().' ('.$this->model.')' : $this->templateName();
    }

    /** What is still missing before it can be written; empty when ready. */
    public function missing(): array
    {
        $action = $this->plannedAction();

        return array_values(array_filter([
            blank($this->brand) && $action !== 'prices' && ! $this->odoo_template_id ? 'merk' : null,
            blank($this->model) && $action !== 'prices' ? 'type/uitvoering' : null,
            $action !== 'prices' && ! $this->odoo_template_id && ! $this->odoo_category_id ? 'categorie' : null,
            $this->cost_price === null ? 'kostprijs' : null,
            $this->sales_price === null ? 'verkoopprijs' : null,
        ]));
    }
}
