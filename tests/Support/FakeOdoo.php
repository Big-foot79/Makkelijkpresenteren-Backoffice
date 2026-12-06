<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A tiny in-memory Odoo behind Http::fake, for the JSON-2 calls the backoffice makes (search, search_read,
 * search_count, create, write). Creating a template or adding an attribute value makes variants, like Odoo.
 */
class FakeOdoo
{
    public array $db = [];

    public array $calls = [];

    private int $nextId = 10000;

    public function __construct(public string $host = 'odoo.example.test')
    {
        $this->db = [
            'product.attribute' => [12 => ['id' => 12, 'name' => 'Uitvoering']],
            'product.attribute.value' => [273 => ['id' => 273, 'attribute_id' => 12, 'name' => '85BZ35P']],
            'product.template' => [
                617 => ['id' => 617, 'name' => 'Voorbeeld - VX35 Series -', 'list_price' => 0.0],
                700 => ['id' => 700, 'name' => 'Los - Product -', 'list_price' => 100.0],
            ],
            'product.template.attribute.line' => [149 => ['id' => 149, 'product_tmpl_id' => 617, 'attribute_id' => 12, 'value_ids' => [273]]],
            'product.template.attribute.value' => [485 => ['id' => 485, 'product_tmpl_id' => 617, 'product_attribute_value_id' => 273, 'price_extra' => 3000.0]],
            'product.product' => [
                6736 => ['id' => 6736, 'product_tmpl_id' => 617, 'barcode' => '4900000000011', 'standard_price' => 0.0, 'product_template_attribute_value_ids' => [485]],
                800 => ['id' => 800, 'product_tmpl_id' => 700, 'barcode' => false, 'standard_price' => 0.0, 'product_template_attribute_value_ids' => []],
            ],
            'product.tag' => [86 => ['id' => 86, 'name' => 'VOORBEELD']],
            'product.category' => [42 => ['id' => 42, 'complete_name' => 'Video / Signage / Display']],
        ];
    }

    public function fake(): self
    {
        Http::fake(["{$this->host}/json/2/*" => fn (Request $r) => $this->handle($r)]);

        return $this;
    }

    /** @return list<array{model: string, method: string, params: array}> */
    public function writes(): array
    {
        return array_values(array_filter($this->calls, fn ($c) => in_array($c['method'], ['create', 'write'], true)));
    }

    private function handle(Request $r): mixed
    {
        [$model, $method] = array_slice(explode('/', parse_url($r->url(), PHP_URL_PATH)), -2);
        $p = $r->data();
        $this->calls[] = ['model' => $model, 'method' => $method, 'params' => $p];

        $result = match ($method) {
            'search' => array_slice(array_column($this->find($model, $p['domain'] ?? []), 'id'), 0, ($p['limit'] ?? 0) ?: null),
            'search_read' => array_map(fn ($row) => $this->present($model, $row), array_slice($this->find($model, $p['domain'] ?? []), $p['offset'] ?? 0, ($p['limit'] ?? 0) ?: null)),
            'search_count' => count($this->find($model, $p['domain'] ?? [])),
            'create' => array_map(fn ($vals) => $this->create($model, $vals), $p['vals_list']),
            'write' => $this->write($model, $p['ids'], $p['vals']),
            default => null,
        };

        return Http::response(json_encode($result), 200, ['Content-Type' => 'application/json']);
    }

    private function find(string $model, array $domain): array
    {
        return array_values(array_filter($this->db[$model] ?? [], function ($row) use ($domain) {
            foreach ($domain as [$field, $op, $value]) {
                $actual = match ($field) {
                    'product_template_attribute_value_ids.product_attribute_value_id' => array_map(fn ($id) => $this->db['product.template.attribute.value'][$id]['product_attribute_value_id'], $row['product_template_attribute_value_ids']),
                    default => $row[$field] ?? null,
                };
                $ok = match ($op) {
                    '=' => is_array($actual) ? in_array($value, $actual, true) : $actual == $value,
                    '=ilike' => mb_strtolower((string) $actual) === mb_strtolower((string) $value),
                    'in' => in_array($actual, $value, true),
                    default => true,
                };
                if (! $ok) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function present(string $model, array $row): array
    {
        if ($model === 'product.product') {
            // Like Odoo: sales price = template price + the variant's price_extra.
            $row['lst_price'] = (float) ($this->db['product.template'][$row['product_tmpl_id']]['list_price'] ?? 0)
                + array_sum(array_map(fn ($id) => (float) $this->db['product.template.attribute.value'][$id]['price_extra'], $row['product_template_attribute_value_ids'] ?? []));
        }

        foreach (['product_tmpl_id', 'attribute_id'] as $m2o) {
            if (isset($row[$m2o]) && is_int($row[$m2o])) {
                $row[$m2o] = [$row[$m2o], 'naam'];
            }
        }

        return $row;
    }

    private function create(string $model, array $vals): int
    {
        $id = $this->nextId++;
        $lines = $vals['attribute_line_ids'] ?? [];
        unset($vals['attribute_line_ids']);
        $this->db[$model][$id] = ['id' => $id] + $vals;

        if ($model === 'product.template.attribute.line' && isset($vals['value_ids'][0][2]) && $this->keepsSingleVariant($vals)) {
            return $id;
        }

        if ($model === 'product.template') {
            if ($lines === []) {
                $this->db['product.product'][$this->nextId] = ['id' => $this->nextId++, 'product_tmpl_id' => $id, 'barcode' => false, 'standard_price' => 0.0, 'product_template_attribute_value_ids' => []];
            }
            foreach ($lines as [, , $line]) {
                $lineId = $this->create('product.template.attribute.line', ['product_tmpl_id' => $id, 'attribute_id' => $line['attribute_id'], 'value_ids' => []]);
                $this->write('product.template.attribute.line', [$lineId], ['value_ids' => array_map(fn ($v) => [4, $v], $line['value_ids'][0][2])]);
            }
        }

        return $id;
    }

    /** Odoo: one single value on a template whose only variant has no values goes to that variant. */
    private function keepsSingleVariant(array $line): bool
    {
        $values = $line['value_ids'][0][2];
        $variants = array_filter($this->db['product.product'], fn ($v) => $v['product_tmpl_id'] === $line['product_tmpl_id']);

        if (count($values) !== 1 || count($variants) !== 1 || reset($variants)['product_template_attribute_value_ids'] !== []) {
            return false;
        }

        $lineId = array_key_last($this->db['product.template.attribute.line']);
        $this->db['product.template.attribute.line'][$lineId]['value_ids'] = $values;
        $ptav = $this->create('product.template.attribute.value', ['product_tmpl_id' => $line['product_tmpl_id'], 'product_attribute_value_id' => $values[0], 'price_extra' => 0.0]);
        $this->db['product.product'][reset($variants)['id']]['product_template_attribute_value_ids'] = [$ptav];

        return true;
    }

    private function write(string $model, array $ids, array $vals): bool
    {
        foreach ($ids as $id) {
            if ($model === 'product.template.attribute.line' && isset($vals['value_ids'])) {
                foreach ($vals['value_ids'] as [$cmd, $valueId]) {
                    $line = &$this->db[$model][$id];
                    $line['value_ids'][] = $valueId;
                    $ptav = $this->create('product.template.attribute.value', ['product_tmpl_id' => $line['product_tmpl_id'], 'product_attribute_value_id' => $valueId, 'price_extra' => 0.0]);
                    $this->db['product.product'][$this->nextId] = ['id' => $this->nextId++, 'product_tmpl_id' => $line['product_tmpl_id'], 'barcode' => false, 'standard_price' => 0.0, 'product_template_attribute_value_ids' => [$ptav]];
                    unset($line);
                }
                unset($vals['value_ids']);
            }
            $this->db[$model][$id] = array_merge($this->db[$model][$id], $vals);
        }

        return true;
    }
}
