<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Staff\SubmissionSummary;
use Illuminate\Support\Carbon;

/**
 * Minta barang -> draft RFQ (purchase.order) in the outlet's company. Purchasing picks the supplier when
 * approving (payload.odoo_partner_id) and confirms the RFQ in Odoo, which then creates the receipt staff record.
 *
 * Each line is in the product's own unit (what staff counted in) and expected on the needed date. Who asked,
 * who approved, and the staff note go into an internal note in the chatter: the RFQ's "note" field is the
 * terms and conditions printed for the supplier. A retry finds the RFQ by its origin (APP:<id>) and only
 * adds the note if the first attempt stopped before it.
 *
 * Payload: odoo_partner_id, supplier_name, lines[{odoo_product_id, product_name, uom, quantity}], needed_by, note.
 */
class PurchaseRequestWriter implements SubmissionWriter
{
    use WritesIdempotently;

    private const MODEL = 'purchase.order';

    /** Expected arrival on the needed day, outlet time. */
    private const ARRIVAL_TIME = '09:00';

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $ctx = $this->companyContext($submission);

        if ($existing = $this->findExisting($odoo, self::MODEL, $submission, $ctx)) {
            $this->ensureNote($odoo, $submission, $existing->id, $ctx);

            return $existing;
        }

        $p = $submission->payload;

        if (empty($p['odoo_partner_id'])) {
            throw new OdooException('Permintaan barang belum punya supplier; purchasing harus memilihnya saat menyetujui.');
        }

        $productIds = array_map(fn ($l) => (int) $l['odoo_product_id'], $p['lines']);
        $uoms = [];
        foreach ($odoo->searchRead('product.product', [['id', 'in', $productIds]], ['uom_id'], 0, $ctx) as $row) {
            $uoms[(int) $row['id']] = is_array($row['uom_id']) ? (int) $row['uom_id'][0] : (int) $row['uom_id'];
        }
        if ($missing = array_diff($productIds, array_keys($uoms))) {
            throw new OdooException('Produk tidak ditemukan di Odoo: '.implode(', ', $missing).'.');
        }

        $planned = isset($p['needed_by'])
            ? Carbon::parse($p['needed_by'].' '.self::ARRIVAL_TIME, config('app.display_timezone'))->utc()->format('Y-m-d H:i:s')
            : null;

        $id = $odoo->create(self::MODEL, [
            'partner_id' => (int) $p['odoo_partner_id'],
            // With the outlet's company in context, Odoo picks that company's receipt operation (its own warehouse).
            config('odoo.ref_field') => $this->ref($submission),
            'order_line' => array_map(fn ($line) => [0, 0, array_filter([
                'product_id' => (int) $line['odoo_product_id'],
                'product_qty' => (float) $line['quantity'],
                'uom_id' => $uoms[(int) $line['odoo_product_id']],
                'date_planned' => $planned,
            ], fn ($v) => $v !== null)], $p['lines']),
        ], $ctx);

        $this->postNote($odoo, $submission, $id, $ctx);

        return new OdooResult(self::MODEL, $id, $this->readName($odoo, self::MODEL, $id, $ctx));
    }

    private function ensureNote(OdooGateway $odoo, Submission $submission, int $orderId, array $ctx): void
    {
        $posted = $odoo->searchRead('mail.message', [
            ['model', '=', self::MODEL], ['res_id', '=', $orderId], ['body', 'ilike', $this->ref($submission)],
        ], ['id'], 1, $ctx);

        if (! $posted) {
            $this->postNote($odoo, $submission, $orderId, $ctx);
        }
    }

    /** An internal note (mail.mt_note): never e-mailed to the supplier, even once they follow the order. */
    private function postNote(OdooGateway $odoo, Submission $submission, int $orderId, array $ctx): void
    {
        $odoo->call(self::MODEL, 'message_post', [$orderId], [
            'body' => $this->noteHtml($submission),
            'body_is_html' => true,
            'message_type' => 'comment',
            'subtype_xmlid' => 'mail.mt_note',
            'context' => $ctx,
        ]);
    }

    private function noteHtml(Submission $submission): string
    {
        $p = $submission->payload;
        $e = fn (?string $v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $tz = config('app.display_timezone');
        $who = $submission->staffMember?->name ?? 'back office';

        $html = "<p><b>{$e($this->ref($submission))}</b> Permintaan barang dari aplikasi KOKI.</p>"
            ."<p>Diminta {$e($who)} ({$e($submission->outlet->name)}), {$submission->created_at->timezone($tz)->format('d/m/Y H.i')} WIB.";
        if (isset($p['needed_by'])) {
            $html .= ' Dibutuhkan '.Carbon::createFromFormat('!Y-m-d', $p['needed_by'])->format('d/m/Y').'.';
        }
        $html .= '</p>';

        if ($submission->decided_at) {
            $html .= "<p>Disetujui {$e($submission->decidedBy?->name ?? 'back office')}, {$submission->decided_at->timezone($tz)->format('d/m/Y H.i')} WIB.</p>";
        }

        $html .= '<ul>'.implode('', array_map(fn ($l) => sprintf(
            '<li>%s: %s %s</li>', $e($l['product_name'] ?? "Produk #{$l['odoo_product_id']}"), SubmissionSummary::qty($l['quantity']), $e($l['uom'] ?? ''),
        ), $p['lines'])).'</ul>';

        if (! empty($p['note'])) {
            $html .= "<p>Catatan staf: {$e($p['note'])}</p>";
        }

        return $html;
    }
}
