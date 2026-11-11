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

    private const PREFIXES = [
        'stock.scrap' => 'SP/',
        'purchase.order' => 'P',
        'stock.picking' => 'WH/IN/',
    ];

    public function searchRead(string $model, array $domain, array $fields = ['id'], int $limit = 0): array
    {
        $this->calls[] = "search_read {$model}";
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

    public function create(string $model, array $values): int
    {
        $this->calls[] = "create {$model}";
        $id = count($this->records[$model] ?? []) + 1;
        $prefix = self::PREFIXES[$model] ?? strtoupper($model).'/';
        $this->records[$model][$id] = ['id' => $id, 'name' => $prefix.str_pad((string) $id, 5, '0', STR_PAD_LEFT), 'state' => 'draft'] + $values;

        return $id;
    }

    public function call(string $model, string $method, array $args = [], array $kwargs = []): mixed
    {
        $this->calls[] = "{$method} {$model}";
        $ids = $args[0] ?? [];

        if (in_array($method, ['action_validate', 'button_validate', 'button_confirm'], true)) {
            foreach ((array) $ids as $id) {
                $this->records[$model][$id]['state'] = 'done';
            }

            return true;
        }

        if ($method === 'read') {
            $fields = $kwargs['fields'] ?? $args[1] ?? ['id'];

            return array_map(
                fn ($id) => array_intersect_key($this->records[$model][$id] ?? [], array_flip([...$fields, 'id'])),
                (array) $ids,
            );
        }

        throw new OdooException("FakeOdooGateway does not implement {$model}.{$method}");
    }
}
