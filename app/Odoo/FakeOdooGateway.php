<?php

namespace App\Odoo;

/**
 * In-memory stand-in for Odoo, for tests and for running the app before an Odoo
 * staging database exists. Supports simple [field, '=', value] domains only.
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

    private const PREFIXES = [
        'stock.move' => 'SP/',
        'purchase.order' => 'P',
        'stock.picking' => 'WH/IN/',
    ];

    public function searchRead(string $model, array $domain, array $fields = ['id'], int $limit = 0, array $context = []): array
    {
        $this->calls[] = "search_read {$model}";
        $this->contexts[] = $context;
        $rows = array_values(array_filter($this->records[$model] ?? [], function ($row) use ($domain) {
            foreach ($domain as [$field, $op, $value]) {
                if ($op !== '=' || ($row[$field] ?? null) !== $value) {
                    return false;
                }
            }

            return true;
        }));

        $rows = array_map(fn ($row) => array_intersect_key($row, array_flip([...$fields, 'id'])), $rows);

        return $limit ? array_slice($rows, 0, $limit) : $rows;
    }

    public function create(string $model, array $values, array $context = []): int
    {
        $this->calls[] = "create {$model}";
        $this->contexts[] = $context;
        $id = count($this->records[$model] ?? []) + 1;
        $prefix = self::PREFIXES[$model] ?? strtoupper($model).'/';
        $name = $prefix.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
        $this->records[$model][$id] = ['id' => $id, 'name' => $name, 'reference' => $name, 'state' => 'draft'] + $values;

        return $id;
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
