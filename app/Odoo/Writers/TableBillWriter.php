<?php

namespace App\Odoo\Writers;

use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Models\TableBill;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Puts dishes marked out at the kitchen or bar on the table's bill in the outlet's Odoo POS cashier (POS phase P5),
 * through pos.order.sync_from_ui, the public method Odoo's own self-order uses:
 * - a draft order for a table lands on that table's open bill of the same cashier, so the cashier sees one bill;
 * - every line carries the guest order line's uuid: a line already in Odoo (on any bill, paid or not) is not sent
 *   again, and a line resent to the same bill updates instead of duplicating;
 * - Odoo writes the order's amounts as sent, so they are the open bill's existing lines plus the new ones (Odoo's
 *   own price recompute would also reprice the cashier's lines and drop their discounts). Odoo recomputes the
 *   totals from the lines when the bill is paid.
 * Needs an open session of the cashier; without one the job retries and then shows as failed in the back office.
 */
class TableBillWriter implements SubmissionWriter
{
    use BillsTableLines;

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $lines = GuestOrderLine::with(['order.table', 'order.outlet', 'order.bill'])
            ->where('bill_submission_id', $submission->id)->whereNotNull('served_at')->whereNull('billed_at')->get();
        if ($lines->isEmpty()) {
            // Put back on the Siap saji screen before it was sent, or already on the bill.
            return new OdooResult('pos.order', (int) GuestOrderLine::where('bill_submission_id', $submission->id)->max('odoo_order_id'), null);
        }

        $order = $lines->first()->order;
        $outlet = $order->outlet;
        if (! $outlet->odoo_pos_config_id) {
            throw new OdooException("{$outlet->name} belum punya kasir mode restoran di Odoo. Jalankan sinkron menu, lalu kirim ulang.");
        }
        $company = $outlet->odoo_pos_company_id ?: $outlet->odoo_company_id;
        $ctx = ['allowed_company_ids' => [$company]];
        $config = $outlet->odoo_pos_config_id;
        $table = $order->table->odoo_table_id;

        $session = $odoo->searchRead('pos.session', [['config_id', '=', $config], ['state', '=', 'opened']], ['id'], 1, $ctx)[0] ?? null;
        if (! $session) {
            throw new OdooException("Kasir {$outlet->name} belum membuka sesi di Odoo. Buka sesi kasir, lalu kirim ulang.");
        }

        // A line already in Odoo is on a bill: mark it and do not send it again.
        $inOdoo = $this->linesInOdoo($odoo, $lines->pluck('uuid')->all(), $ctx);
        $this->markBilled($lines, $inOdoo);
        $send = $lines->reject(fn (GuestOrderLine $l) => isset($inOdoo[$l->uuid]))->values();
        if ($send->isEmpty()) {
            return new OdooResult('pos.order', (int) $lines->max(fn ($l) => $inOdoo[$l->uuid]['order_id']), null);
        }

        // The table's bill in Odoo: this bill's own order, or (the first time) the cashier's open order for the table
        // that is not another bill of the table. pos_restaurant puts a draft sent with a table on the table's newest
        // open order, so once a table has split bills in Odoo each is sent by its uuid alone and given its table after.
        $tableBill = $order->bill;
        $others = $tableBill ? TableBill::where('table_session_id', $tableBill->table_session_id)->whereKeyNot($tableBill->id)
            ->whereNotNull('odoo_order_uuid')->pluck('odoo_order_uuid')->all() : [];
        $fields = ['id', 'uuid', 'state', 'amount_paid', 'amount_return'];
        $bill = null;
        if ($tableBill?->odoo_order_uuid) {
            $found = $odoo->searchRead('pos.order', [['uuid', '=', $tableBill->odoo_order_uuid]], $fields, 1, $ctx)[0] ?? null;
            // Paid in the cashier already: what comes out of the kitchen now starts a new order for this bill.
            $bill = ($found['state'] ?? null) === 'draft' ? $found : null;
        } elseif ($table && (! $tableBill || $tableBill->number === 1)) {
            $domain = [['table_id', '=', $table], ['state', '=', 'draft'], ['config_id', '=', $config]];
            if ($others) {
                $domain[] = ['uuid', 'not in', $others];
            }
            $bill = $odoo->searchRead('pos.order', $domain, $fields, 1, $ctx)[0] ?? null;
        }
        $uuid = $bill['uuid'] ?? (string) Str::uuid();
        // Take away has no table in Odoo: each order its own bill, found again by its uuid.
        $withTable = $table && $others === [];

        $kept = $bill ? $odoo->searchRead('pos.order.line', [['order_id', '=', (int) $bill['id']]], ['uuid', 'price_subtotal', 'price_subtotal_incl'], 0, $ctx) : [];
        $kept = array_filter($kept, fn ($l) => ! $send->contains('uuid', $l['uuid'] ?? null));

        $rows = $send->map(fn (GuestOrderLine $l) => $this->lineValues($l));
        $total = array_sum(array_column($kept, 'price_subtotal_incl')) + $rows->sum('price_subtotal_incl');
        $untaxed = array_sum(array_column($kept, 'price_subtotal')) + $rows->sum('price_subtotal');

        $odoo->call('pos.order', 'sync_from_ui', [], [
            'orders' => [[
                'uuid' => $uuid,
                'session_id' => (int) $session['id'],
                'state' => 'draft',
                ...($withTable ? ['table_id' => $table] : []),
                ...($outlet->odoo_fiscal_position_id ? ['fiscal_position_id' => $outlet->odoo_fiscal_position_id] : []),
                'amount_total' => round($total, 2),
                'amount_tax' => round($total - $untaxed, 2),
                'amount_paid' => (float) ($bill['amount_paid'] ?? 0),
                'amount_return' => (float) ($bill['amount_return'] ?? 0),
                'lines' => $rows->map(fn ($vals) => [0, 0, $vals])->all(),
            ]],
            'context' => $ctx,
        ]);
        if ($table && ! $withTable && ! $bill) {
            $created = $odoo->searchRead('pos.order', [['uuid', '=', $uuid]], ['id'], 1, $ctx)[0] ?? null;
            if ($created) {
                $odoo->call('pos.order', 'write', [(int) $created['id']], ['vals' => ['table_id' => $table], 'context' => $ctx]);
            }
        }
        $tableBill?->forceFill(['odoo_order_uuid' => $uuid])->save();

        $inOdoo = $this->linesInOdoo($odoo, $send->pluck('uuid')->all(), $ctx);
        $missing = $send->reject(fn (GuestOrderLine $l) => isset($inOdoo[$l->uuid]));
        if ($missing->isNotEmpty()) {
            throw new OdooException('Odoo tidak menyimpan '.$missing->pluck('name')->implode(', ').' di tagihan meja.');
        }
        $this->markBilled($send, $inOdoo);

        $orderId = (int) $send->max(fn ($l) => $inOdoo[$l->uuid]['order_id']);
        $name = $odoo->searchRead('pos.order', [['id', '=', $orderId]], ['pos_reference'], 1, $ctx)[0]['pos_reference'] ?? null;

        return new OdooResult('pos.order', $orderId, $name ?: null);
    }

    /** @return array<string, array{id: int, order_id: int}> keyed by line uuid */
    private function linesInOdoo(OdooGateway $odoo, array $uuids, array $ctx): array
    {
        $found = [];
        foreach ($odoo->searchRead('pos.order.line', [['uuid', 'in', $uuids]], ['id', 'uuid', 'order_id'], 0, $ctx) as $row) {
            $found[$row['uuid']] = ['id' => (int) $row['id'], 'order_id' => (int) (is_array($row['order_id']) ? $row['order_id'][0] : $row['order_id'])];
        }

        return $found;
    }

    private function markBilled(Collection $lines, array $inOdoo): void
    {
        foreach ($lines as $line) {
            if (isset($inOdoo[$line->uuid]) && ! $line->billed_at) {
                $line->forceFill(['billed_at' => now(), 'odoo_order_id' => $inOdoo[$line->uuid]['order_id'], 'odoo_line_id' => $inOdoo[$line->uuid]['id']])->save();
            }
        }
    }
}
