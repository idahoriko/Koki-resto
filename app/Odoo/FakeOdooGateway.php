<?php

namespace App\Odoo;

/**
 * In-memory stand-in for Odoo, for tests and for running the app before an Odoo
 * staging database exists. Domains: [field, op, value] with =, !=, in, not in, <, >, <=, >=, ilike
 * (many2one compared by id). res.partner and product.product follow a simplified multi-company rule: a
 * record with a company_id is only seen when that company is in allowed_company_ids. A field made with
 * perCompany() reads like Odoo's company-dependent fields (standard_price): the value of the first allowed company.
 */
class FakeOdooGateway implements OdooGateway
{
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $records = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var list<array> context passed with every call, in order */
    public array $contexts = [];

    /** Set to true to make action_scrap answer like Odoo does when stock is too low. */
    public bool $scrapShortage = false;

    /** Context of every stock.picking button_validate call. */
    public array $validateContexts = [];

    /** A window action for button_validate to answer with (a wizard) instead of validating. */
    public ?array $validateWizard = null;

    /** Set to true to make stock.quant.action_apply_inventory answer with Odoo's conflict wizard. */
    public bool $applyConflict = false;

    private const PREFIXES = [
        'stock.move' => 'SP/',
        'purchase.order' => 'P',
        'stock.picking' => 'WH/IN/',
    ];

    /** A company-dependent value, e.g. standard_price: [company id => value], 0 for other companies. */
    public static function perCompany(array $values): array
    {
        return ['__per_company__' => $values];
    }

    private const COMPANY_RULE_MODELS = ['res.partner', 'product.product'];

    public function searchRead(string $model, array $domain, array $fields = ['id'], int $limit = 0, array $context = []): array
    {
        $this->calls[] = "search_read {$model}";
        $this->contexts[] = $context;
        $rows = array_values(array_filter($this->records[$model] ?? [], function ($row) use ($model, $domain, $context) {
            if (in_array($model, self::COMPANY_RULE_MODELS, true) && isset($context['allowed_company_ids']) && is_array($row['company_id'] ?? null)
                && ! in_array($row['company_id'][0], $context['allowed_company_ids'], true)) {
                return false;
            }
            foreach ($domain as [$field, $op, $value]) {
                $actual = $row[$field] ?? null;
                $actual = is_array($actual) && array_is_list($actual) && is_int($actual[0] ?? null) ? $actual[0] : $actual;
                $ok = match ($op) {
                    '=' => $actual === $value,
                    '!=' => $actual !== $value,
                    'in' => in_array($actual, $value, true),
                    'not in' => ! in_array($actual, $value, true),
                    '>' => $actual > $value,
                    '<' => $actual < $value,
                    '>=' => $actual >= $value,
                    '<=' => $actual <= $value,
                    'ilike' => is_string($actual) && str_contains(mb_strtolower($actual), mb_strtolower($value)),
                    default => throw new OdooException("FakeOdooGateway does not support the domain operator {$op}"),
                };
                if (! $ok) {
                    return false;
                }
            }

            return true;
        }));

        $company = $context['allowed_company_ids'][0] ?? null;
        $rows = array_map(fn ($row) => array_map(
            fn ($v) => is_array($v) && array_key_exists('__per_company__', $v) ? ($v['__per_company__'][$company] ?? 0) : $v,
            array_intersect_key($row, array_flip([...$fields, 'id'])),
        ), $rows);

        return $limit ? array_slice($rows, 0, $limit) : $rows;
    }

    public function create(string $model, array $values, array $context = []): int
    {
        $this->calls[] = "create {$model}";
        $this->contexts[] = $context;
        $id = max([0, ...array_keys($this->records[$model] ?? [])]) + 1;
        $prefix = self::PREFIXES[$model] ?? strtoupper($model).'/';
        $name = $prefix.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
        $this->records[$model][$id] = ['id' => $id] + $values + ['name' => $name, 'reference' => $name, 'state' => 'draft'];

        return $id;
    }

    /** create() through call(): stock.quant in inventory mode reuses the quant of that product and location, as Odoo does. */
    private function createRecord(string $model, array $vals, array $context): int
    {
        if ($model === 'stock.quant' && ($context['inventory_mode'] ?? false)) {
            foreach ($this->records['stock.quant'] ?? [] as $id => $q) {
                if ($q['product_id'] === $vals['product_id'] && $q['location_id'] === $vals['location_id']) {
                    $this->records['stock.quant'][$id]['inventory_quantity'] = $vals['inventory_quantity'];

                    return $id;
                }
            }
            $vals += ['quantity' => 0];
        }

        return $this->create($model, $vals, $context);
    }

    public function call(string $model, string $method, array $ids = [], array $params = []): mixed
    {
        $this->calls[] = "{$method} {$model}";
        $this->contexts[] = $params['context'] ?? [];

        if ($method === 'action_scrap') {
            if ($this->scrapShortage) {
                return ['type' => 'ir.actions.act_window', 'res_model' => 'stock.warn.insufficient.qty.scrap'];
            }
            foreach ($ids as $id) {
                $this->records[$model][$id]['state'] = 'done';
                $this->records[$model][$id]['is_scrap'] = true;
            }

            return true;
        }

        if ($method === 'message_post') {
            foreach ((array) $ids as $id) {
                $this->create('mail.message', ['model' => $model, 'res_id' => $id, ...array_diff_key($params, ['context' => true])], $params['context'] ?? []);
            }

            return count((array) $ids) === 1 ? max(array_keys($this->records['mail.message'])) : null;
        }

        if ($method === 'create') {
            return array_map(fn ($vals) => $this->createRecord($model, $vals, $params['context'] ?? []), $params['vals_list']);
        }

        if ($model === 'stock.quant' && $method === 'action_apply_inventory') {
            if ($this->applyConflict) {
                return ['type' => 'ir.actions.act_window', 'res_model' => 'stock.inventory.conflict'];
            }
            foreach ($ids as $id) {
                $quant = &$this->records['stock.quant'][$id];
                $diff = $quant['inventory_quantity'] - ($quant['quantity'] ?? 0);
                $name = $params['context']['inventory_name'] ?? 'Product Quantity Updated';
                $this->create('stock.move', ['product_id' => $quant['product_id'], 'quantity' => abs($diff), 'is_inventory' => true,
                    'inventory_name' => $name, 'reference' => $name, 'state' => 'done'], $params['context'] ?? []);
                $quant['quantity'] = $quant['inventory_quantity'];
                unset($quant['inventory_quantity'], $quant);
            }

            return null;
        }

        if ($method === 'write') {
            foreach ($ids as $id) {
                $this->records[$model][$id] = [...$this->records[$model][$id] ?? ['id' => $id], ...$params['vals']];
            }

            return true;
        }

        if ($model === 'stock.picking' && $method === 'button_validate') {
            $this->validateContexts[] = $params['context'] ?? [];
            if ($this->validateWizard) {
                return $this->validateWizard;
            }
        }

        if (in_array($method, ['action_validate', 'button_validate', 'button_confirm'], true)) {
            foreach ((array) $ids as $id) {
                $this->records[$model][$id]['state'] = 'done';
            }

            return true;
        }

        if ($method === 'read') {
            $fields = $params['fields'] ?? ['id'];

            return array_map(
                fn ($id) => array_intersect_key($this->records[$model][$id] ?? [], array_flip([...$fields, 'id'])),
                (array) $ids,
            );
        }

        throw new OdooException("FakeOdooGateway does not implement {$model}.{$method}");
    }
}
