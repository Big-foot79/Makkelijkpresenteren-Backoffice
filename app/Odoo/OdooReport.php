<?php

namespace App\Odoo;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\OdooTemplate;
use App\Models\OdooVariant;
use App\Models\SupplierItem;
use App\Models\Task;
use App\Support\Brands;

/**
 * The Odoo report: products to clean up, with who made them and, where the backoffice knows the
 * product, a proposed name in the house style "Merk - Serie/Type - extra -". Proposals are only
 * shown; applying them in Odoo comes later, behind the write switch.
 */
class OdooReport
{
    /** Findings that go into the task; "naming", "no_barcode" and "series_price" are only shown in their own tabs. */
    /** @var array<int, int> product ids that are in Odoo more than once */
    private array $doubleProducts = [];

    public const IMPORTANT = ['no_category', 'code_as_name', 'duplicate_barcode', 'duplicate_product'];

    public function evaluate(): string
    {
        $duplicates = OdooVariant::query()->whereNotNull('barcode')
            ->selectRaw('barcode, count(*) as n')->groupBy('barcode')->having('n', '>', 1)->pluck('barcode')->flip();

        // One backoffice product linked to variants of more than one Odoo product (e.g. in a series and loose,
        // under the shop's EAN and a distributor's EAN).
        $this->doubleProducts = OdooVariant::query()->whereNotNull('product_id')
            ->selectRaw('product_id, count(distinct odoo_template_id) as n')->groupBy('product_id')->having('n', '>', 1)->pluck('product_id')->flip()->all();

        $counts = array_fill_keys(array_keys(OdooTemplate::FINDINGS), 0);
        $new = 0;

        OdooTemplate::query()->with(['variants.product:id,brand,sku,name'])->each(function (OdooTemplate $t) use ($duplicates, &$counts, &$new) {
            $findings = $this->findings($t, $duplicates->all());

            foreach ($findings as $f) {
                $counts[$f]++;
            }

            $important = array_values(array_intersect($findings, self::IMPORTANT));
            $hadImportant = array_intersect($t->findings ?? [], self::IMPORTANT) !== [];

            if ($important !== [] && ! $hadImportant) {
                $new++;
            }

            $t->forceFill([
                'findings' => $findings ?: null,
                'proposed_name' => array_intersect($findings, ['code_as_name', 'naming']) ? $this->proposeName($t) : null,
                'findings_since' => $important === [] ? null : ($t->findings_since ?? now()),
            ])->save();
        });

        $this->summaryTask($new);

        return collect($counts)->filter()->map(fn ($n, $k) => mb_strtolower(OdooTemplate::FINDINGS[$k]).": {$n}")->implode(', ') ?: 'niets op te ruimen';
    }

    /** @return list<string> */
    public function findings(OdooTemplate $t, array $duplicateBarcodes = []): array
    {
        $name = trim($t->name);
        $goods = in_array($t->type, ['consu', 'product', null], true);
        $codeAsName = ! str_contains($name, ' ');

        return array_values(array_filter([
            $t->category_id === null ? 'no_category' : null,
            $codeAsName ? 'code_as_name' : null,
            ! $codeAsName && ! str_contains($name, ' - ') ? 'naming' : null,
            $goods && $t->variants->contains(fn (OdooVariant $v) => $v->barcode === null) ? 'no_barcode' : null,
            $t->variants->contains(fn (OdooVariant $v) => $v->barcode !== null && isset($duplicateBarcodes[$v->barcode])) ? 'duplicate_barcode' : null,
            $t->variants->contains(fn (OdooVariant $v) => $v->product_id !== null && isset($this->doubleProducts[$v->product_id])) ? 'duplicate_product' : null,
            // House style: a series costs 0 and each variant carries its full price (Sony BZ35L).
            $t->attribute_count === 1 && $t->variant_count > 1 && (float) $t->list_price > 0 ? 'series_price' : null,
        ]));
    }

    /**
     * "Merk - Type - extra -" for a single product, from what the backoffice knows of its barcode
     * (the linked product, or a distributor article). Templates with several variants are a series:
     * their name needs a person ("Sony - BZ35L Series -"), so no proposal.
     */
    public function proposeName(OdooTemplate $t): ?string
    {
        if ($t->variants->count() !== 1) {
            return null;
        }

        $variant = $t->variants->first();
        $item = $variant->barcode ? SupplierItem::query()->where('ean', $variant->barcode)->whereNotNull('mpn')->orderByDesc('is_listed')->first(['brand', 'mpn', 'description']) : null;

        $brand = Brands::canonical($variant->product?->brand ?? $item?->brand ?? self::tagBrand($t));
        $model = $item?->mpn ?? $variant->product?->sku;

        if (! $brand || ! $model) {
            return null;
        }

        $name = trim($t->name);
        $rest = preg_match('/^\d{8,14}$/', $name) || ! str_contains($name, ' ') ? '' : $name;
        // What is left of the current name after brand and model is the "extra" part.
        $rest = trim(str_ireplace([$brand, $model], '', $rest), ' -–,');
        $rest = preg_replace('/\s{2,}/', ' ', $rest);

        return implode(' - ', array_filter([$brand, $model, $rest !== '' ? $rest : null])).' -';
    }

    private static function tagBrand(OdooTemplate $t): ?string
    {
        // Brands are tags in Odoo (SONY, LG, YEALINK): take the first tag that is not a series or feature.
        return collect($t->tags ?? [])->first(fn ($tag) => preg_match('/^[A-Za-z][A-Za-z\-\s]+$/', $tag) && ! preg_match('/\d/', $tag));
    }

    public function summaryTask(int $new = 0): void
    {
        $open = OdooTemplate::query()->whereNotNull('findings_since')->count();
        $task = Task::query()->active()->where('kind', TaskKind::Other)->where('data->type', 'odoo_report')->first();

        if ($open === 0) {
            $task?->resolve(TaskStatus::Done, 'Niets meer op te ruimen in Odoo');

            return;
        }

        if (! $task && $new === 0) {
            return;
        }

        ($task ?? new Task(['kind' => TaskKind::Other, 'status' => TaskStatus::Open]))->fill([
            'title' => "Odoo: {$open} producten op te ruimen".($new ? " ({$new} nieuw)" : ''),
            'description' => 'Zonder categorie, met een EAN of modelnummer als naam, een dubbele barcode, of een product dat twee keer in Odoo staat (bijv. in een serie en los, onder twee EAN\'s). '
                .'Zie Odoo → Odoo-rapport; per product staat wie het aanmaakte en, waar de backoffice het product kent, een naamvoorstel. '
                .'Aanpassen doe je voorlopig in Odoo zelf.',
            'data' => ['type' => 'odoo_report', 'open' => $open, 'new' => $new],
        ])->save();
    }
}
