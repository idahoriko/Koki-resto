<?php

namespace App\Odoo\Writers;

use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * Removes portions a manager approved cancelling from the table's open bill in the Odoo POS cashier
 * (CancelGuestOrder::atCashier), through pos.order.sync_from_ui: delete the line when none is left, otherwise lower
 * its quantity and subtotals. Odoo logs the change in the bill's chatter; this adds a note with the reason, who asked
 * and who approved. Like a table bill, the order's amounts are written as sent: the bill's lines after the change.
 *
 * Idempotent: a line already gone or already at the new quantity is not sent again, and the note carries
 * APP:<submission> so a retry does not post it twice. A paid bill cannot change; the void then fails visibly.
 */
class TableBillVoidWriter implements SubmissionWriter
{
    use BillsTableLines;
    use WritesIdempotently;

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $p = $submission->payload;
        $line = GuestOrderLine::with(['order.outlet', 'menuItem'])->find($p['line_id'] ?? 0)
            ?? throw new OdooException('Menu yang dibatalkan tidak ditemukan.');
        $outlet = $line->order->outlet;
        $ctx = ['allowed_company_ids' => [$outlet->odoo_pos_company_id ?: $outlet->odoo_company_id]];
        if (! $line->odoo_order_id || ! $line->odoo_line_id) {
            throw new OdooException("{$line->name} belum tercatat di tagihan kasir.");
        }

        $bill = $odoo->searchRead('pos.order', [['id', '=', $line->odoo_order_id]],
            ['id', 'uuid', 'state', 'session_id', 'table_id', 'pos_reference', 'amount_paid', 'amount_return'], 1, $ctx)[0]
            ?? throw new OdooException('Tagihan meja tidak ditemukan di kasir.');
        if ($bill['state'] !== 'draft') {
            throw new OdooException("Tagihan {$bill['pos_reference']} sudah dibayar; batalkan lewat refund di kasir.");
        }

        $lines = collect($odoo->searchRead('pos.order.line', [['order_id', '=', (int) $bill['id']]],
            ['id', 'uuid', 'qty', 'price_subtotal', 'price_subtotal_incl'], 0, $ctx))->keyBy('id');
        $current = $lines->get($line->odoo_line_id);
        $want = $line->qty;

        if ($current && (float) $current['qty'] > $want) {
            $vals = $want > 0 ? $this->lineValues($line, $want) : null;
            $others = $lines->except($line->odoo_line_id);
            $total = $others->sum('price_subtotal_incl') + ($vals['price_subtotal_incl'] ?? 0);
            $untaxed = $others->sum('price_subtotal') + ($vals['price_subtotal'] ?? 0);

            $odoo->call('pos.order', 'sync_from_ui', [], [
                'orders' => [[
                    'uuid' => $bill['uuid'],
                    'session_id' => (int) (is_array($bill['session_id']) ? $bill['session_id'][0] : $bill['session_id']),
                    'state' => 'draft',
                    'table_id' => (int) (is_array($bill['table_id']) ? $bill['table_id'][0] : $bill['table_id']),
                    'amount_total' => round($total, 2),
                    'amount_tax' => round($total - $untaxed, 2),
                    'amount_paid' => (float) $bill['amount_paid'],
                    'amount_return' => (float) $bill['amount_return'],
                    'lines' => [$vals
                        ? [1, $line->odoo_line_id, ['qty' => $want, 'price_subtotal' => $vals['price_subtotal'], 'price_subtotal_incl' => $vals['price_subtotal_incl']]]
                        : [2, $line->odoo_line_id]],
                ]],
                'context' => $ctx,
            ]);
        }

        $ref = $this->ref($submission);
        $noted = $odoo->searchRead('mail.message', [['model', '=', 'pos.order'], ['res_id', '=', (int) $bill['id']], ['body', 'ilike', $ref]], ['id'], 1, $ctx);
        if (! $noted) {
            $odoo->call('pos.order', 'message_post', [(int) $bill['id']], [
                'body' => "Dibatalkan dari aplikasi KOKI Resto: {$p['summary']} · {$p['reason']} · diminta {$p['requested_by']} · disetujui {$p['approved_by']} (manager) ({$ref})",
                'message_type' => 'comment',
                'subtype_xmlid' => 'mail.mt_note',
                'context' => $ctx,
            ]);
        }

        return new OdooResult('pos.order', (int) $bill['id'], $bill['pos_reference'] ?: null);
    }
}
