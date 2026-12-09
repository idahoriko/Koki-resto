<?php

namespace App\Odoo\Sync;

use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Odoo\OdooGateway;
use App\Ordering\CancelGuestOrder;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;

/**
 * Finds dishes the app put on a table's bill that the Odoo cashier then deleted or lowered without the app (no
 * manager's PIN), and records them as unapproved cancellations for the report. Reads only; Odoo is not changed.
 * Lines with a void still on its way to Odoo are left alone, so an approved cancellation is never counted twice.
 */
class CheckTableBills
{
    /** How far back billed dishes are checked. */
    public const DAYS = 2;

    public function __construct(private OdooGateway $odoo, private CancelGuestOrder $cancel) {}

    /** @return int dishes found changed in Odoo */
    public function forTenant(): int
    {
        $voiding = Submission::where('type', SubmissionType::TableBillVoid)
            ->whereIn('status', [SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Failed])
            ->get()->map(fn (Submission $s) => (int) ($s->payload['line_id'] ?? 0))->filter()->all();

        $lines = GuestOrderLine::with('order.outlet')->whereNotNull('billed_at')->whereNotNull('odoo_line_id')
            ->whereNull('cancelled_at')->where('qty', '>', 0)->where('billed_at', '>=', now()->subDays(self::DAYS))
            ->whereNotIn('id', $voiding)->get();

        // A bill stays in the Odoo company it was written to, which need not be the outlet's company now (Obonk Solo's
        // cashier moved from POS OBONK SOLO to OBONK SOLO, 9 Dec 2026). Lines are read by id, so read them with every
        // company the integration user may use: a line hidden by Odoo's company rule would look deleted.
        $companies = $lines->isEmpty() ? [] : array_map(fn ($c) => (int) $c['id'], $this->odoo->searchRead('res.company', [], ['id']));

        $found = 0;
        foreach ($lines->groupBy(fn (GuestOrderLine $l) => $l->order->outlet_id) as $group) {
            $outlet = $group->first()->order->outlet;
            $ctx = ['allowed_company_ids' => $companies ?: [$outlet->odoo_pos_company_id ?: $outlet->odoo_company_id]];
            $inOdoo = collect($this->odoo->searchRead('pos.order.line', [['id', 'in', $group->pluck('odoo_line_id')->all()]], ['id', 'qty'], 0, $ctx))
                ->keyBy('id');

            foreach ($group as $line) {
                $row = $inOdoo->get($line->odoo_line_id);
                $qty = $row ? (int) round((float) $row['qty']) : 0;
                if ($qty < $line->qty) {
                    $this->cancel->goneFromOdoo($line, $line->qty - $qty, $row
                        ? 'Dikurangi langsung di kasir (tanpa persetujuan)'
                        : 'Dihapus langsung di kasir (tanpa persetujuan)');
                    $found++;
                }
            }
        }

        return $found;
    }
}
