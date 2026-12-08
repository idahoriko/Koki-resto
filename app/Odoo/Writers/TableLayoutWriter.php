<?php

namespace App\Odoo\Writers;

use App\Jobs\SyncMenuForTenant;
use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * A change to the outlet's tables (App\Ordering\TableEditor: the outlet manager's or back office's) on the floor plan of the Odoo restaurant
 * cashier: add a table, change its number or seats, or archive it. Odoo 20 lays the floor out itself, so a table is
 * only its floor, number and seats.
 *
 * Idempotent by the table's number on its floor (a table number is unique there): adding finds a table with that
 * number, archived ones included, and brings it back instead of adding another. Afterwards the menu sync copies the
 * tables again, so a new table gets its QR without waiting for the schedule.
 */
class TableLayoutWriter implements SubmissionWriter
{
    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $p = $submission->payload;
        $outlet = $submission->outlet;
        $company = $outlet->odoo_pos_company_id ?: $outlet->odoo_company_id
            ?: throw new OdooException("Outlet {$outlet->name} belum dihubungkan ke perusahaan Odoo.");
        $ctx = ['allowed_company_ids' => [(int) $company]];
        $values = ['table_number' => (int) $p['number'], 'seats' => (int) $p['seats']];

        $id = match ($p['action']) {
            'add' => $this->add($odoo, (int) $p['odoo_floor_id'], $values, $ctx),
            'update' => $this->change($odoo, (int) $p['odoo_table_id'], $values, $ctx),
            'deactivate' => $this->change($odoo, (int) $p['odoo_table_id'], ['active' => false], $ctx),
            default => throw new OdooException("Perubahan meja \"{$p['action']}\" tidak dikenal."),
        };

        SyncMenuForTenant::dispatch($submission->tenant_id);

        return new OdooResult('restaurant.table', $id, "Meja {$p['number']}");
    }

    private function add(OdooGateway $odoo, int $floor, array $values, array $ctx): int
    {
        $existing = $odoo->searchRead('restaurant.table', [['floor_id', '=', $floor], ['table_number', '=', $values['table_number']]],
            ['id', 'active'], 1, [...$ctx, 'active_test' => false])[0] ?? null;
        if ($existing) {
            return $this->change($odoo, (int) $existing['id'], [...$values, 'active' => true], $ctx);
        }

        return $odoo->create('restaurant.table', ['floor_id' => $floor, ...$values], $ctx);
    }

    private function change(OdooGateway $odoo, int $id, array $values, array $ctx): int
    {
        if (! $id) {
            throw new OdooException('Meja ini belum tersalin dari kasir Odoo.');
        }
        $odoo->call('restaurant.table', 'write', [$id], ['vals' => $values, 'context' => $ctx]);

        return $id;
    }
}
