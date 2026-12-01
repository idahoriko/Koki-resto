<?php

namespace App\Odoo\Writers;

use App\Models\GuestOrderLine;
use App\Models\Submission;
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
    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $lines = GuestOrderLine::with(['order.table', 'order.outlet'])
            ->where('bill_submission_id', $submission->id)->whereNotNull('prepared_at')->whereNull('billed_at')->get();
        if ($lines->isEmpty()) {
            // Put back on the kitchen screen before it was sent, or already on the bill.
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

        $bill = $odoo->searchRead('pos.order', [['table_id', '=', $table], ['state', '=', 'draft'], ['config_id', '=', $config]],
            ['id', 'uuid', 'amount_paid', 'amount_return'], 1, $ctx)[0] ?? null;
        $kept = $bill ? $odoo->searchRead('pos.order.line', [['order_id', '=', (int) $bill['id']]], ['uuid', 'price_subtotal', 'price_subtotal_incl'], 0, $ctx) : [];
        $kept = array_filter($kept, fn ($l) => ! $send->contains('uuid', $l['uuid'] ?? null));

        $rows = $send->map(fn (GuestOrderLine $l) => $this->lineValues($l));
        $total = array_sum(array_column($kept, 'price_subtotal_incl')) + $rows->sum('price_subtotal_incl');
        $untaxed = array_sum(array_column($kept, 'price_subtotal')) + $rows->sum('price_subtotal');

        $odoo->call('pos.order', 'sync_from_ui', [], [
            'orders' => [[
                'uuid' => $bill['uuid'] ?? (string) Str::uuid(),
                'session_id' => (int) $session['id'],
                'state' => 'draft',
                'table_id' => $table,
                'amount_total' => round($total, 2),
                'amount_tax' => round($total - $untaxed, 2),
                'amount_paid' => (float) ($bill['amount_paid'] ?? 0),
                'amount_return' => (float) ($bill['amount_return'] ?? 0),
                'lines' => $rows->map(fn ($vals) => [0, 0, $vals])->all(),
            ]],
            'context' => $ctx,
        ]);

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

    /**
     * An Odoo order line as the cashier makes it: price before tax with the options' extras, the product's taxes,
     * the chosen option values, and subtotals with and without tax.
     *
     * @return array<string, mixed>
     */
    private function lineValues(GuestOrderLine $line): array
    {
        $taxes = $line->menuItem?->taxes ?? throw new OdooException("{$line->name} sudah tidak ada di menu; pajaknya tidak diketahui.");
        $included = array_sum(array_map(fn ($t) => $t['included'] ? $t['amount'] : 0, $taxes)) / 100;
        $excluded = array_sum(array_map(fn ($t) => $t['included'] ? 0 : $t['amount'], $taxes)) / 100;
        $untaxed = (float) $line->price * $line->qty / (1 + $included);
        $values = array_column($line->options, 'value');

        return array_filter([
            'product_id' => $line->odoo_product_id,
            'qty' => $line->qty,
            'price_unit' => (float) $line->price,
            'discount' => 0,
            'price_subtotal' => round($untaxed, 2),
            'price_subtotal_incl' => round($untaxed * (1 + $included + $excluded), 2),
            'tax_ids' => [[6, 0, array_map(fn ($t) => (int) $t['id'], $taxes)]],
            'attribute_value_ids' => [[6, 0, array_map(fn ($o) => (int) $o['value_id'], $line->options)]],
            'full_product_name' => $values ? "{$line->name} (".implode(', ', $values).')' : $line->name,
            'uuid' => $line->uuid,
            'note' => $line->note,
        ], fn ($v) => $v !== null);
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
