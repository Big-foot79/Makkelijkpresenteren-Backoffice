<?php

namespace App\Odoo;

use App\Models\Setting;
use RuntimeException;

/**
 * Turns a single product in Odoo into a series ("Merk - Serie -" with attribute Uitvoering), keeping the
 * product itself: Odoo gives an attribute with one single value to the existing variant instead of
 * recreating it, so its id, barcode, cost price and every quote that points at it stay the same.
 * The price moves from the template to the variant (price_extra), as with the Sony BZ35L.
 */
class OdooSeries
{
    private array $steps = [];

    public function __construct(private readonly OdooClient $odoo) {}

    /** Proposed series name from a type: TE8615A-B2AG → TE15A-B2AG (size digits out). */
    public static function seriesFromModel(?string $model): ?string
    {
        if (! $model || ! preg_match('/^([A-Z]+)(\d{2})(\d{2}.*)$/', $model, $m)) {
            return null;
        }

        return $m[1].$m[3].' Series';
    }

    /** @return string what was done (or, trial, would be done) */
    public function convert(int $templateId, string $name, string $value, bool $trial): string
    {
        $this->steps = [];
        $template = $this->odoo->searchRead('product.template', [['id', '=', $templateId]], ['id', 'name', 'list_price', 'attribute_line_ids', 'product_variant_ids'], 1)[0]
            ?? throw new RuntimeException('Product niet gevonden in Odoo.');

        if ($template['attribute_line_ids'] !== []) {
            throw new RuntimeException('Dit product heeft al kenmerken: het is al een serie.');
        }

        if (count($template['product_variant_ids']) !== 1) {
            throw new RuntimeException('Dit product heeft meer dan één variant: niet automatisch om te zetten.');
        }

        $variantId = (int) $template['product_variant_ids'][0];
        $price = (float) $template['list_price'];
        $attributeId = (int) Setting::read('odoo.attribute_id')
            ?: ($this->odoo->search('product.attribute', [['name', '=', 'Uitvoering']], 1)[0] ?? throw new RuntimeException('Kenmerk "Uitvoering" niet gevonden in Odoo.'));

        $this->steps[] = "\"{$template['name']}\" wordt serie \"{$name}\"";
        $this->steps[] = "het bestaande product (id {$variantId}) wordt Uitvoering {$value}, met dezelfde barcode, kostprijs en offertes";
        $this->steps[] = 'verkoopprijs € '.number_format($price, 2, '.', '').' verhuist naar de uitvoering; serieprijs € 0';

        if ($trial) {
            return 'Proefrun: '.implode('; ', $this->steps);
        }

        $valueId = $this->odoo->search('product.attribute.value', [['attribute_id', '=', $attributeId], ['name', '=', $value]], 1)[0]
            ?? $this->odoo->create('product.attribute.value', ['attribute_id' => $attributeId, 'name' => $value]);

        $this->odoo->create('product.template.attribute.line', ['product_tmpl_id' => $templateId, 'attribute_id' => $attributeId, 'value_ids' => [[6, 0, [$valueId]]]]);

        // Odoo must have kept the product: same id, still active, now with the value.
        $variant = $this->odoo->searchRead('product.product', [['id', '=', $variantId]], ['id', 'active', 'product_template_attribute_value_ids'], 1)[0] ?? null;

        if (! $variant || ! ($variant['active'] ?? true) || count($variant['product_template_attribute_value_ids'] ?? []) !== 1) {
            throw new RuntimeException("Odoo heeft het product niet behouden zoals verwacht (id {$variantId}). Controleer het product in Odoo voordat je verder gaat.");
        }

        $ptavId = (int) $variant['product_template_attribute_value_ids'][0];
        $this->odoo->write('product.template.attribute.value', [$ptavId], ['price_extra' => $price]);
        $this->odoo->write('product.template', [$templateId], ['list_price' => 0.0, 'name' => $name]);
        $this->odoo->write('product.template', [$templateId], ['name' => $name], ['lang' => 'en_US']);

        return implode('; ', $this->steps);
    }

    /**
     * House style for series prices: the template costs 0 and each variant carries its full price.
     * A series priced on its smallest model (template = 32" price, the rest as a difference) is
     * rewritten to that; every variant keeps exactly the same price.
     */
    public function zeroBasePrice(int $templateId, bool $trial): string
    {
        $template = $this->odoo->searchRead('product.template', [['id', '=', $templateId]], ['id', 'name', 'list_price', 'attribute_line_ids'], 1)[0]
            ?? throw new RuntimeException('Product niet gevonden in Odoo.');

        if (count($template['attribute_line_ids']) !== 1) {
            throw new RuntimeException('Alleen voor een serie met één kenmerk.');
        }

        $base = (float) $template['list_price'];

        if ($base == 0.0) {
            return 'Serieprijs is al 0';
        }

        $before = collect($this->odoo->searchRead('product.product', [['product_tmpl_id', '=', $templateId]], ['id', 'lst_price']))->pluck('lst_price', 'id');
        $values = $this->odoo->searchRead('product.template.attribute.value', [['product_tmpl_id', '=', $templateId]], ['id', 'name', 'price_extra']);
        $steps = collect($values)->map(fn ($v) => sprintf('%s: %s + %s = %s', $v['name'], number_format($base, 2, '.', ''), number_format((float) $v['price_extra'], 2, '.', ''), number_format($base + (float) $v['price_extra'], 2, '.', '')))->all();

        if ($trial) {
            return 'Proefrun: serieprijs € '.number_format($base, 2, '.', '').' naar 0, volle prijs per variant ('.implode('; ', $steps).')';
        }

        foreach ($values as $v) {
            $this->odoo->write('product.template.attribute.value', [$v['id']], ['price_extra' => round($base + (float) $v['price_extra'], 2)]);
        }
        $this->odoo->write('product.template', [$templateId], ['list_price' => 0.0]);

        // Every variant must have kept its price.
        $after = collect($this->odoo->searchRead('product.product', [['product_tmpl_id', '=', $templateId]], ['id', 'lst_price']))->pluck('lst_price', 'id');
        $changed = $before->filter(fn ($price, $id) => abs((float) $price - (float) ($after[$id] ?? 0)) > 0.009);

        if ($changed->isNotEmpty()) {
            throw new RuntimeException('Na het omzetten wijkt de prijs van '.$changed->count().' variant(en) af. Controleer de serie in Odoo.');
        }

        return 'Serieprijs naar 0, volle prijs per variant: '.implode('; ', $steps);
    }
}
