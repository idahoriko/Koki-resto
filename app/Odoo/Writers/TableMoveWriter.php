<?php

namespace App\Odoo\Writers;

use App\Models\DiningTable;
use App\Models\Submission;
use App\Models\TableBill;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * Guests moved to another table (App\Ordering\TableOccupancy::move): their bills already in the Odoo cashier move to
 * the new table, so the cashier finds them there. Writing the same table again changes nothing, so a retry is safe.
 * A bill paid meanwhile stays where it was paid.
 */
class TableMoveWriter implements SubmissionWriter
{
    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $p = $submission->payload;
        $outlet = $submission->outlet;
        $table = DiningTable::find($p['dining_table_id'] ?? 0);
        if (! $table?->odoo_table_id) {
            throw new OdooException("{$p['to']} belum ada di denah kasir Odoo. Jalankan sinkron menu, lalu kirim ulang.");
        }
        $ctx = ['allowed_company_ids' => [$outlet->odoo_pos_company_id ?: $outlet->odoo_company_id]];
        $uuids = TableBill::whereIn('id', $p['bill_ids'] ?? [])->whereNotNull('odoo_order_uuid')->pluck('odoo_order_uuid')->all();

        $orders = $uuids ? $odoo->searchRead('pos.order', [['uuid', 'in', $uuids], ['state', '=', 'draft']], ['id', 'table_id'], 0, $ctx) : [];
        $ids = array_map(fn ($o) => (int) $o['id'], $orders);
        if ($ids) {
            $odoo->call('pos.order', 'write', $ids, ['vals' => ['table_id' => $table->odoo_table_id], 'context' => $ctx]);
        }

        return new OdooResult('pos.order', $ids[0] ?? 0, null);
    }
}
