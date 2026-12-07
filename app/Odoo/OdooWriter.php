<?php

namespace App\Odoo;

use App\Models\JobRun;
use App\Models\OdooExport;
use App\Models\Setting;
use RuntimeException;

/**
 * Writes one checked proposal to Odoo, or (trial) only says what it would do. Three cases:
 *
 * - prices:  the barcode is already in Odoo. Cost price on the variant; the sales price as the variant's
 *            price_extra in a series (template price 0, as with the Sony BZ35L) or as the template price.
 * - variant: a value "Uitvoering: <type>" in a series: an existing template, one with the same name,
 *            or a new template "Merk - Serie - extra -" with list price 0.
 * - new:     a single product "Merk - Type - extra -".
 *
 * It never deletes, never moves a variant, and refuses anything that would make Odoo rebuild existing
 * variants (adding an attribute to a template that has variants without it), so quotes keep their products.
 */
class OdooWriter
{
    private array $steps = [];

    private bool $trial = true;

    /** The sales price could not be written (e.g. a variant with two attributes): don't record it as written. */
    private bool $priceNotSet = false;

    public function __construct(private readonly OdooClient $odoo) {}

    /** @return array{variant_id: ?int, summary: string} */
    public function write(OdooExport $export, bool $trial): array
    {
        $this->trial = $trial;
        $this->steps = [];
        $this->priceNotSet = false;

        $missing = $export->missing();
        if ($missing !== []) {
            throw new RuntimeException('Ontbreekt: '.implode(', ', $missing));
        }

        // Which product in Odoo: the chosen variant; else by every EAN of the product (own and distributors').
        $eans = array_values(array_unique(array_filter(array_merge([$export->ean], $export->product?->supplier_eans ?? []))));
        $existing = match (true) {
            $export->odoo_variant_id !== null => $this->odoo->searchRead('product.product', [['id', '=', $export->odoo_variant_id]], ['id', 'barcode', 'product_tmpl_id', 'product_template_attribute_value_ids'], 1),
            $eans !== [] => $this->odoo->searchRead('product.product', [['barcode', 'in', $eans]], ['id', 'barcode', 'product_tmpl_id', 'product_template_attribute_value_ids'], 3),
            default => [],
        };

        if (count($existing) > 1) {
            throw new RuntimeException('Dit product staat meer dan één keer in Odoo (barcodes '.implode(', ', $eans).'): eerst de dubbele opruimen, of kies Prijzen bijwerken bij het juiste product in het Odoo-rapport.');
        }

        $variantId = match (true) {
            $existing !== [] => $this->prices($export, $existing[0]),
            $export->plannedAction() === 'variant' => $this->variant($export),
            default => $this->single($export),
        };

        return ['variant_id' => $variantId, 'summary' => implode('; ', $this->steps), 'price_not_set' => $this->priceNotSet];
    }

    /** The product is already in Odoo: only cost and sales price. */
    private function prices(OdooExport $export, array $variant): int
    {
        $templateId = (int) $variant['product_tmpl_id'][0];
        $ptavs = $variant['product_template_attribute_value_ids'] ?? [];

        // Chosen as "this is the same product" and it has no barcode yet: give it ours, so it is recognised from now on.
        $barcode = filled($export->ean) && ! (is_string($variant['barcode'] ?? null) && $variant['barcode'] !== '') ? ['barcode' => $export->ean] : [];
        $this->apply('product.product', $variant['id'], ['standard_price' => (float) $export->cost_price] + $barcode,
            "kostprijs € {$export->cost_price}".($barcode ? ", barcode {$export->ean}" : ''));

        if (count($ptavs) > 1) {
            $this->priceNotSet = true;
            $this->steps[] = 'verkoopprijs niet gezet: variant heeft meerdere kenmerken';
        } elseif (count($ptavs) === 1) {
            $this->setPriceExtra($templateId, (int) $ptavs[0], (float) $export->sales_price);
        } else {
            $this->apply('product.template', $templateId, ['list_price' => (float) $export->sales_price], "verkoopprijs € {$export->sales_price}");
        }

        return (int) $variant['id'];
    }

    /** A single product: one template, one variant. */
    private function single(OdooExport $export): ?int
    {
        $name = $export->templateName();
        $templateId = $this->create('product.template', $this->templateValues($export, $name, (float) $export->sales_price), "nieuw product \"{$name}\"");

        if (! $templateId) {
            $this->steps[] = "barcode {$export->ean}, kostprijs € {$export->cost_price}";

            return null;
        }

        $variantId = $this->odoo->search('product.product', [['product_tmpl_id', '=', $templateId]], 1)[0]
            ?? throw new RuntimeException('Odoo maakte het product aan, maar zonder variant.');

        $this->apply('product.product', $variantId, array_filter(['barcode' => $export->ean, 'standard_price' => (float) $export->cost_price], fn ($v) => $v !== null), "barcode {$export->ean}, kostprijs € {$export->cost_price}");

        return $variantId;
    }

    /** A value of "Uitvoering" in a series, like 85BZ35P in "Sony - BZ35L Series -". */
    private function variant(OdooExport $export): ?int
    {
        $name = $export->templateName();
        $templateId = $export->odoo_template_id
            ?: ($this->odoo->search('product.template', [['name', '=', $name]], 1)[0] ?? null);

        // Check the series before anything is created. An existing series keeps its own attribute
        // ("Uitvoering", or e.g. "size" with values like "55 inch"); a new series gets "Uitvoering".
        $line = $templateId ? $this->seriesLine((int) $templateId) : null;
        $attributeId = $line ? (int) (is_array($line['attribute_id']) ? $line['attribute_id'][0] : $line['attribute_id']) : $this->attributeId();

        $valueId = $this->odoo->search('product.attribute.value', [['attribute_id', '=', $attributeId], ['name', '=', $export->model]], 1)[0]
            ?? $this->create('product.attribute.value', ['attribute_id' => $attributeId, 'name' => $export->model], "kenmerkwaarde \"{$export->model}\"");

        if (! $templateId) {
            $values = $this->templateValues($export, $name, 0.0);
            $values['attribute_line_ids'] = $valueId ? [[0, 0, ['attribute_id' => $attributeId, 'value_ids' => [[6, 0, [$valueId]]]]]] : [];
            $templateId = $this->create('product.template', $values, "nieuwe serie \"{$name}\" met Uitvoering {$export->model}");
        } elseif ($valueId && in_array($valueId, $line['value_ids'], true)) {
            $this->steps[] = "{$export->model} staat al in de serie";
        } else {
            $this->apply('product.template.attribute.line', $line['id'], ['value_ids' => [[4, $valueId]]], "{$export->model} toegevoegd aan de serie");
        }

        if (! $templateId || ! $valueId || $this->trial) {
            $this->steps[] = "barcode {$export->ean}, kostprijs € {$export->cost_price}, verkoopprijs € {$export->sales_price}";

            return null;
        }

        $variant = $this->odoo->searchRead('product.product', [
            ['product_tmpl_id', '=', $templateId],
            ['product_template_attribute_value_ids.product_attribute_value_id', '=', $valueId],
        ], ['id', 'barcode', 'product_template_attribute_value_ids'], 1)[0] ?? throw new RuntimeException("Odoo maakte geen variant voor Uitvoering {$export->model}.");

        if (is_string($variant['barcode'] ?? null) && $variant['barcode'] !== '' && $variant['barcode'] !== $export->ean) {
            throw new RuntimeException("Uitvoering {$export->model} bestaat al in deze serie met barcode {$variant['barcode']}: niets veranderd.");
        }

        $this->apply('product.product', $variant['id'], array_filter(['barcode' => $export->ean, 'standard_price' => (float) $export->cost_price], fn ($v) => $v !== null), "barcode {$export->ean}, kostprijs € {$export->cost_price}");
        $this->setPriceExtra((int) $templateId, (int) $variant['product_template_attribute_value_ids'][0], (float) $export->sales_price);

        return (int) $variant['id'];
    }

    /** The one attribute line of an existing series; refuses templates where adding a variant is not safe. */
    private function seriesLine(int $templateId): array
    {
        $lines = $this->odoo->searchRead('product.template.attribute.line', [['product_tmpl_id', '=', $templateId]], ['id', 'attribute_id', 'value_ids']);

        if (count($lines) > 1) {
            throw new RuntimeException('Deze serie heeft meer dan één kenmerk: voeg de variant in Odoo zelf toe.');
        }

        if ($lines === []) {
            // Adding an attribute to a template that already has a product would make Odoo replace that product.
            throw new RuntimeException('Dit product in Odoo is nog geen serie (geen kenmerk). Gebruik eerst "Tot serie maken" in het Odoo-rapport; dat houdt het bestaande product.');
        }

        return $lines[0];
    }

    /** Price of a variant in a series: price_extra on its attribute value, on top of the template price. */
    private function setPriceExtra(int $templateId, int $ptavId, float $price): void
    {
        $base = (float) ($this->odoo->searchRead('product.template', [['id', '=', $templateId]], ['list_price'], 1)[0]['list_price'] ?? 0);
        $extra = round($price - $base, 2);

        $this->apply('product.template.attribute.value', $ptavId, ['price_extra' => $extra], 'verkoopprijs € '.number_format($price, 2, '.', '').($base > 0 ? " (serieprijs {$base} + {$extra})" : ''));
    }

    private function templateValues(OdooExport $export, string $name, float $listPrice): array
    {
        return array_filter([
            'name' => $name,
            'type' => 'consu',
            'is_storable' => Setting::read('odoo.storable', '1') === '1',
            'sale_ok' => true,
            'purchase_ok' => true,
            'list_price' => $listPrice,
            'categ_id' => $export->odoo_category_id,
            'company_id' => (int) Setting::read('odoo.company_id', '1') ?: null,
            'product_tag_ids' => ($tags = $this->tagIds($export)) ? [[6, 0, $tags]] : null,
        ], fn ($v) => $v !== null);
    }

    /** Tags for brand (e.g. SONY) and series (e.g. BZ35L), as in Odoo now; created when missing. */
    private function tagIds(OdooExport $export): array
    {
        $names = array_filter([
            $export->brand ? mb_strtoupper($export->brand) : null,
            filled($export->series) ? mb_strtoupper(trim(preg_replace('/\s+(series|serie)$/i', '', $export->series))) : null,
        ]);

        return array_values(array_filter(array_map(fn ($tag) => $this->odoo->search('product.tag', [['name', '=ilike', $tag]], 1)[0]
            ?? $this->create('product.tag', ['name' => $tag], "tag {$tag}"), $names)));
    }

    private function attributeId(): int
    {
        if ($id = (int) Setting::read('odoo.attribute_id')) {
            return $id;
        }

        return $this->odoo->search('product.attribute', [['name', '=', 'Uitvoering']], 1)[0]
            ?? throw new RuntimeException('Kenmerk "Uitvoering" niet gevonden in Odoo.');
    }

    private function create(string $model, array $values, string $what): ?int
    {
        $this->steps[] = ($this->trial ? 'zou aanmaken: ' : 'aangemaakt: ').$what;

        return $this->trial ? null : $this->odoo->create($model, $values);
    }

    private function apply(string $model, int $id, array $values, string $what): void
    {
        $this->steps[] = ($this->trial ? 'zou zetten: ' : '').$what;

        if (! $this->trial) {
            $this->odoo->write($model, [$id], $values);
        }
    }

    public static function run(JobRun $run, iterable $exports, bool $trial, ?OdooClient $client = null): string
    {
        $writer = new self($client ?? OdooClient::make());
        $done = $failed = 0;

        foreach ($exports as $export) {
            try {
                $result = $writer->write($export, $trial);
                $run->info($export->displayName().': '.$result['summary']);

                $export->update($trial
                    ? ['message' => 'Proefrun: '.$result['summary']]
                    : ['status' => 'done', 'odoo_variant_id' => $result['variant_id'], 'written_at' => now(), 'message' => $result['summary']]
                        // What was not written is not "written by the backoffice" (else it looks changed by hand later).
                        + ($result['price_not_set'] ? ['sales_price' => null] : []));
                $done++;
            } catch (\Throwable $e) {
                $run->warning($export->displayName().': '.$e->getMessage());
                $export->update(['status' => $trial ? $export->status : 'failed', 'message' => ($trial ? 'Proefrun: ' : '').$e->getMessage()]);
                $failed++;
            }
        }

        return sprintf('%s: %d gelukt, %d niet', $trial ? 'Proefrun' : 'Naar Odoo', $done, $failed);
    }
}
