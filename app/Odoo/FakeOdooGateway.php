<?php

namespace App\Odoo;

/**
 * In-memory stand-in for Odoo, for tests and for running the app before an Odoo
 * staging database exists. Domains: [field, op, value] with =, !=, in, not in, <, >, <=, >=, ilike
 * (many2one compared by id). res.partner, product.product, and pos.order.line follow a simplified multi-company rule: a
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

    /** An error message for load (Odoo's import method) to answer with instead of importing. */
    public ?string $loadError = null;

    /** Models the user may not read, answered with Odoo's 403 (e.g. ir.model.data for the integration user). */
    public array $denied = [];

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

    private const COMPANY_RULE_MODELS = ['res.partner', 'product.product', 'pos.order.line'];

    public function searchRead(string $model, array $domain, array $fields = ['id'], int $limit = 0, array $context = []): array
    {
        $this->calls[] = "search_read {$model}";
        $this->contexts[] = $context;
        $rows = $this->matching($model, 'search_read', $domain, $context);

        $company = $context['allowed_company_ids'][0] ?? null;
        $rows = array_map(fn ($row) => array_map(
            fn ($v) => is_array($v) && array_key_exists('__per_company__', $v) ? ($v['__per_company__'][$company] ?? 0) : $v,
            array_intersect_key($row, array_flip([...$fields, 'id'])),
        ), $rows);

        return $limit ? array_slice($rows, 0, $limit) : $rows;
    }

    /**
     * Odoo 19+ formatted_read_group: one row per distinct value of the groupby fields (many2one as Odoo returns it,
     * [id, name] or false), with "field:sum" and "__count" aggregates. No date granularity.
     *
     * @return list<array<string, mixed>>
     */
    private function formattedReadGroup(string $model, array $params): array
    {
        $groupby = $params['groupby'] ?? [];
        $groups = [];
        foreach ($this->matching($model, 'formatted_read_group', $params['domain'] ?? [], $params['context'] ?? []) as $row) {
            $key = json_encode(array_map(fn ($f) => is_array($row[$f] ?? null) ? $row[$f][0] : ($row[$f] ?? false), $groupby));
            $groups[$key] ??= array_combine($groupby, array_map(fn ($f) => $row[$f] ?? false, $groupby)) ?: [];
            foreach ($params['aggregates'] ?? [] as $aggregate) {
                $groups[$key][$aggregate] = ($groups[$key][$aggregate] ?? 0) + match (true) {
                    $aggregate === '__count' => 1,
                    str_ends_with($aggregate, ':sum') => (float) ($row[substr($aggregate, 0, -4)] ?? 0),
                    default => throw new OdooException("FakeOdooGateway does not support the aggregate {$aggregate}"),
                };
            }
        }

        return array_values($groups);
    }

    /** @return list<array<string, mixed>> the records of $model that match $domain, as stored */
    private function matching(string $model, string $method, array $domain, array $context): array
    {
        if (in_array($model, $this->denied, true)) {
            throw new OdooException("Odoo 403 on {$model}.{$method}: You are not allowed to access this model.");
        }

        return array_values(array_filter($this->records[$model] ?? [], function ($row) use ($model, $domain, $context) {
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
    }

    public function create(string $model, array $values, array $context = []): int
    {
        $this->calls[] = "create {$model}";
        $this->contexts[] = $context;
        $id = max([0, ...array_keys($this->records[$model] ?? [])]) + 1;
        $prefix = self::PREFIXES[$model] ?? strtoupper($model).'/';
        $name = $prefix.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
        $this->records[$model][$id] = ['id' => $id] + $values + ['name' => $name, 'reference' => $name, 'state' => 'draft'];

        if ($model === 'product.template') {
            foreach ($values['attribute_line_ids'] ?? [] as [, , $line]) {
                $this->addAttributeLine($id, $line, $context);
            }
        }

        return $id;
    }

    /** Like Odoo, a product's attribute line brings one product.template.attribute.value per value, without extras. */
    private function addAttributeLine(int $template, array $line, array $context): int
    {
        $lineId = $this->create('product.template.attribute.line', [
            'product_tmpl_id' => $template, 'attribute_id' => $line['attribute_id'], 'value_ids' => [], 'sequence' => $line['sequence'] ?? 10,
        ], $context);
        $this->setLineValues($lineId, $line['value_ids'][0][2] ?? [], $context);

        return $lineId;
    }

    /**
     * A line's values (command [6, 0, ids]) as Odoo keeps them: the product's choice of a value taken off is archived
     * (ptav_active), a new or returning value's is active, created without an extra price the first time.
     */
    private function setLineValues(int $lineId, array $valueIds, array $context): void
    {
        $m2o = fn ($v) => is_array($v) ? $v[0] : $v;
        $line = $this->records['product.template.attribute.line'][$lineId];
        $mine = fn ($ptav) => $m2o($ptav['attribute_line_id'] ?? null) === $lineId;
        foreach ($this->records['product.template.attribute.value'] ?? [] as $id => $ptav) {
            if ($mine($ptav)) {
                $this->records['product.template.attribute.value'][$id]['ptav_active'] = in_array($m2o($ptav['product_attribute_value_id']), $valueIds, true);
            }
        }
        foreach ($valueIds as $valueId) {
            $has = collect($this->records['product.template.attribute.value'] ?? [])
                ->contains(fn ($ptav) => $mine($ptav) && $m2o($ptav['product_attribute_value_id']) === $valueId);
            if (! $has) {
                $this->create('product.template.attribute.value', [
                    'product_tmpl_id' => $m2o($line['product_tmpl_id']), 'attribute_line_id' => $lineId, 'attribute_id' => $m2o($line['attribute_id']),
                    'product_attribute_value_id' => $valueId, 'price_extra' => 0.0, 'ptav_active' => true,
                ], $context);
            }
        }
        $this->records['product.template.attribute.line'][$lineId]['value_ids'] = array_values($valueIds);
    }

    /** Command [2, id] on a product's attribute lines: the line goes, and its choices are archived. */
    private function dropAttributeLine(int $lineId): void
    {
        $this->setLineValues($lineId, [], []);
        unset($this->records['product.template.attribute.line'][$lineId]);
    }

    /**
     * Odoo's import method. The "id" column is an external id: the first load creates the record and an ir.model.data
     * row, later loads update it. "field/id" refers to another external id, "field/.id" to a database id. Values stay
     * strings, as Odoo receives them. standard_price is stored for the company in allowed_company_ids, like Odoo's
     * company-dependent cost. Answers {ids, messages} like Odoo.
     */
    private function load(string $model, array $fields, array $data, array $context): array
    {
        if ($this->loadError !== null) {
            return ['ids' => false, 'messages' => [['type' => 'error', 'message' => $this->loadError, 'record' => 0]]];
        }

        $ids = [];
        foreach ($data as $row) {
            $xmlId = null;
            $vals = [];
            foreach ($fields as $i => $field) {
                $value = $row[$i] ?? '';
                if ($field === 'id') {
                    $xmlId = $value;
                } elseif (str_ends_with($field, '/.id')) {
                    $vals[substr($field, 0, -4)] = $value === '' ? false : (int) $value;
                } elseif (str_ends_with($field, '/id')) {
                    $vals[substr($field, 0, -3)] = $value === '' ? false : $this->externalId($value)['res_id'];
                } else {
                    $vals[$field] = $value;
                }
            }

            if (array_key_exists('standard_price', $vals) && isset($context['allowed_company_ids'][0])) {
                $vals['standard_price'] = [$context['allowed_company_ids'][0] => $vals['standard_price']];
            }

            $existing = $xmlId ? $this->externalId($xmlId, false) : null;
            if ($existing) {
                $id = $existing['res_id'];
                $record = &$this->records[$model][$id];
                foreach ($vals as $field => $value) {
                    $record[$field] = $field === 'standard_price'
                        ? self::perCompany(array_replace($record[$field]['__per_company__'] ?? [], $value))
                        : $value;
                }
                unset($record);
            } else {
                if (isset($vals['standard_price'])) {
                    $vals['standard_price'] = self::perCompany($vals['standard_price']);
                }
                $id = max([0, ...array_keys($this->records[$model] ?? [])]) + 1;
                $this->records[$model][$id] = ['id' => $id, ...$vals];
                if ($xmlId) {
                    [$module, $name] = explode('.', $xmlId, 2);
                    $dataId = max([0, ...array_keys($this->records['ir.model.data'] ?? [])]) + 1;
                    $this->records['ir.model.data'][$dataId] = ['id' => $dataId, 'module' => $module, 'name' => $name, 'model' => $model, 'res_id' => $id];
                }
            }
            $ids[] = $id;
        }

        return ['ids' => $ids, 'messages' => []];
    }

    /** The ir.model.data row of "module.name". */
    private function externalId(string $xmlId, bool $required = true): ?array
    {
        [$module, $name] = explode('.', $xmlId, 2) + [1 => ''];
        foreach ($this->records['ir.model.data'] ?? [] as $row) {
            if ($row['module'] === $module && $row['name'] === $name) {
                return $row;
            }
        }
        if ($required) {
            throw new OdooException("FakeOdooGateway: no record found for external id {$xmlId}");
        }

        return null;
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

    /**
     * pos.order.sync_from_ui as Odoo 20 with pos_restaurant runs it: a draft order for a table lands on that table's
     * open draft order of the same cashier (or the order with its uuid); a line whose uuid the order already has is
     * updated, not added; the order's other values (amounts) are written as sent. Needs an open session.
     */
    private function syncPosOrder(array $order, array $context): array
    {
        $session = $this->records['pos.session'][$order['session_id']] ?? null;
        if (! $session || $session['state'] !== 'opened') {
            throw new OdooException('Odoo 422 on pos.order.sync_from_ui: No open session available. Please open a new session to capture the order.');
        }
        $config = is_array($session['config_id']) ? $session['config_id'][0] : $session['config_id'];
        $m2o = fn ($v) => is_array($v) ? $v[0] : $v;
        $existing = collect($this->records['pos.order'] ?? [])->first(fn ($o) => ($o['uuid'] ?? null) === $order['uuid']
            || (($order['state'] ?? null) === 'draft' && isset($order['table_id']) && $m2o($o['table_id'] ?? null) === $order['table_id']
                && ($o['state'] ?? null) === 'draft' && $m2o($o['config_id'] ?? null) === $config));

        $lines = $order['lines'] ?? [];
        unset($order['lines']);
        if ($existing) {
            $id = $existing['id'];
            unset($order['uuid']);
            $this->records['pos.order'][$id] = [...$existing, ...$order];
        } else {
            $id = $this->create('pos.order', [...$order, 'config_id' => $config, 'pos_reference' => 'Order 00001-001-'.str_pad((string) (count($this->records['pos.order'] ?? []) + 1), 4, '0', STR_PAD_LEFT)], $context);
        }
        foreach ($lines as $command) {
            [$op, $lineId] = $command;
            $vals = $command[2] ?? [];
            $mine = fn ($l) => $m2o($l['order_id']) === $id;
            if ($op === 2 || $op === 1) {
                // An update or delete of a line no longer on this order is skipped, as Odoo does.
                $line = $this->records['pos.order.line'][$lineId] ?? null;
                if ($line && $mine($line)) {
                    if ($op === 2) {
                        unset($this->records['pos.order.line'][$lineId]);
                    } else {
                        $this->records['pos.order.line'][$lineId] = [...$line, ...$vals];
                    }
                }

                continue;
            }
            $same = collect($this->records['pos.order.line'] ?? [])->first(fn ($l) => $mine($l) && ($l['uuid'] ?? null) === $vals['uuid']);
            if ($same) {
                $this->records['pos.order.line'][$same['id']] = [...$same, ...$vals];
            } else {
                $this->create('pos.order.line', [...$vals, 'order_id' => $id], $context);
            }
        }

        return $this->records['pos.order'][$id];
    }

    public function call(string $model, string $method, array $ids = [], array $params = []): mixed
    {
        $this->calls[] = "{$method} {$model}";
        $this->contexts[] = $params['context'] ?? [];

        if ($model === 'pos.order' && $method === 'sync_from_ui') {
            return ['pos.order' => array_map(fn ($order) => $this->syncPosOrder($order, $params['context'] ?? []), $params['orders'])];
        }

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

        if ($method === 'formatted_read_group') {
            return $this->formattedReadGroup($model, $params);
        }

        if ($method === 'load') {
            return $this->load($model, $params['fields'], $params['data'], $params['context'] ?? []);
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

        // A product's attribute lines ([0, 0, vals] adds one, [2, id] removes one) and a line's values ([6, 0, ids]).
        if ($method === 'write' && $model === 'product.template' && isset($params['vals']['attribute_line_ids'])) {
            foreach ($ids as $id) {
                foreach ($params['vals']['attribute_line_ids'] as $command) {
                    match ($command[0]) {
                        0 => $this->addAttributeLine($id, $command[2], $params['context'] ?? []),
                        2 => $this->dropAttributeLine($command[1]),
                        default => throw new OdooException("FakeOdooGateway does not support the attribute line command {$command[0]}"),
                    };
                }
            }
            unset($params['vals']['attribute_line_ids']);
        }
        if ($method === 'write' && $model === 'product.template.attribute.line' && isset($params['vals']['value_ids'])) {
            foreach ($ids as $id) {
                $this->setLineValues($id, $params['vals']['value_ids'][0][2], $params['context'] ?? []);
            }
            unset($params['vals']['value_ids']);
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
