<?php

namespace App\Odoo;

use App\Models\JobRun;
use App\Models\OdooCategory;
use App\Models\OdooTemplate;
use App\Models\OdooVariant;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * Reads the saleable Odoo products of one company (Pro-Vision; products without company count too)
 * into a local copy and links each variant to a backoffice product on barcode: the product's own EAN
 * or one of the other EANs distributors use for it. Nothing is written to Odoo.
 */
class OdooCatalog
{
    public function __construct(private readonly OdooReport $report, private readonly OdooPriceCheck $priceCheck) {}

    public function fetch(JobRun $run, ?OdooClient $client = null): string
    {
        $client ??= OdooClient::make();
        $company = (int) Setting::read('odoo.company_id', '1');
        $now = now();

        $tags = collect($client->searchRead('product.tag', [], ['id', 'name']))->pluck('name', 'id');

        foreach ($client->searchRead('product.category', [], ['id', 'complete_name']) as $c) {
            OdooCategory::updateOrCreate(['odoo_id' => $c['id']], ['name' => (string) $c['complete_name']]);
        }

        $templateIds = [];

        foreach ($client->all('product.template', [['sale_ok', '=', true], ['company_id', 'in', [$company, false]]],
            ['id', 'name', 'categ_id', 'product_tag_ids', 'type', 'company_id', 'create_uid', 'create_date', 'write_date', 'product_variant_count', 'list_price']) as $t) {
            OdooTemplate::updateOrCreate(['odoo_id' => $t['id']], [
                'name' => trim((string) $t['name']),
                'category_id' => self::id($t['categ_id'] ?? null),
                'category' => self::label($t['categ_id'] ?? null),
                'tags' => collect($t['product_tag_ids'] ?? [])->map(fn ($id) => $tags->get($id))->filter()->values()->all(),
                'type' => $t['type'] ?? null,
                'company_id' => self::id($t['company_id'] ?? null),
                'created_by' => self::label($t['create_uid'] ?? null),
                'odoo_created_at' => self::date($t['create_date'] ?? null),
                'odoo_updated_at' => self::date($t['write_date'] ?? null),
                'variant_count' => (int) ($t['product_variant_count'] ?? 0),
                'list_price' => $t['list_price'] ?? null,
                'fetched_at' => $now,
            ]);
            $templateIds[] = $t['id'];
        }

        // Which attribute each series uses ("Uitvoering", or e.g. "size").
        $attributes = [];
        foreach (array_chunk($templateIds, 200) as $chunk) {
            foreach ($client->all('product.template.attribute.line', [['product_tmpl_id', 'in', $chunk]], ['product_tmpl_id', 'attribute_id']) as $line) {
                $attributes[self::id($line['product_tmpl_id'])][] = self::label($line['attribute_id']);
            }
        }
        foreach ($templateIds as $id) {
            OdooTemplate::where('odoo_id', $id)->update(['attribute' => implode(', ', $attributes[$id] ?? []) ?: null, 'attribute_count' => count($attributes[$id] ?? [])]);
        }

        $variants = 0;

        foreach (array_chunk($templateIds, 200) as $chunk) {
            foreach ($client->all('product.product', [['product_tmpl_id', 'in', $chunk]],
                ['id', 'product_tmpl_id', 'display_name', 'barcode', 'default_code', 'standard_price', 'lst_price']) as $v) {
                OdooVariant::updateOrCreate(['odoo_id' => $v['id']], [
                    'odoo_template_id' => self::id($v['product_tmpl_id']),
                    'name' => trim((string) $v['display_name']),
                    'barcode' => self::text($v['barcode'] ?? null),
                    'default_code' => self::text($v['default_code'] ?? null),
                    'cost_price' => $v['standard_price'] ?? null,
                    'sales_price' => $v['lst_price'] ?? null,
                    'fetched_at' => $now,
                ]);
                $variants++;
            }
        }

        // Archived or no longer saleable in Odoo: drop from the local copy.
        $goneTemplates = OdooTemplate::query()->where(fn ($q) => $q->whereNull('fetched_at')->orWhere('fetched_at', '<', $now))->delete();
        OdooVariant::query()->where(fn ($q) => $q->whereNull('fetched_at')->orWhere('fetched_at', '<', $now))->delete();

        $linked = $this->link();
        $run->info(count($templateIds)." producten met {$variants} varianten gelezen, {$linked} varianten gekoppeld aan de backoffice".($goneTemplates ? ", {$goneTemplates} niet meer in Odoo" : ''));

        $report = $this->report->evaluate();
        $prices = $this->priceCheck->run();
        $barcodes = app(OdooBarcodeProposals::class)->run();

        return sprintf('%d Odoo-producten (%d varianten): %d gekoppeld aan de backoffice; %s; %s; %d barcodevoorstellen',
            count($templateIds), $variants, $linked, $report, $prices, $barcodes);
    }

    /** Link variants to backoffice products on barcode: own EAN first, then the other EANs at distributors. */
    public function link(): int
    {
        $byEan = Product::query()->whereNotNull('ean')->pluck('id', 'ean');
        $bySupplierEan = [];

        Product::query()->whereNotNull('supplier_eans')->get(['id', 'supplier_eans'])
            ->each(function (Product $p) use (&$bySupplierEan) {
                foreach ($p->supplier_eans ?? [] as $ean) {
                    $bySupplierEan[$ean] ??= $p->id;
                }
            });

        $linked = 0;

        OdooVariant::query()->each(function (OdooVariant $v) use ($byEan, $bySupplierEan, &$linked) {
            $barcode = $v->barcode;
            [$productId, $by] = match (true) {
                $barcode !== null && $byEan->has($barcode) => [$byEan->get($barcode), 'ean'],
                $barcode !== null && isset($bySupplierEan[$barcode]) => [$bySupplierEan[$barcode], 'supplier_ean'],
                default => [null, null],
            };

            if ($v->product_id !== $productId || $v->matched_by !== $by) {
                $v->update(['product_id' => $productId, 'matched_by' => $by]);
            }

            $linked += $productId ? 1 : 0;
        });

        return $linked;
    }

    private static function id(mixed $many2one): ?int
    {
        return is_array($many2one) ? (int) $many2one[0] : (is_int($many2one) ? $many2one : null);
    }

    private static function label(mixed $many2one): ?string
    {
        return is_array($many2one) ? (string) ($many2one[1] ?? '') : null;
    }

    private static function text(mixed $value): ?string
    {
        // Odoo sends false for an empty field.
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value, 'UTC') : null;
    }
}
