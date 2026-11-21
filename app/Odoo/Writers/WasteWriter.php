<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Staff\SubmissionSummary;

/**
 * Catat waste -> scrap in Odoo 20.
 *
 * Odoo 20 removed the stock.scrap model: a scrap is a stock.move from the outlet's stock location to its
 * scrap location, finished with stock.move.action_scrap (which marks it is_scrap and done).
 * JSON-2 runs every call in its own transaction, so a crash can leave a draft move behind. A retry finds
 * that move by its reference and finishes it instead of creating a second one.
 *
 * The staff reason goes on the move as a scrap reason tag (found by name, made once if back office has none),
 * and the waste photo is attached to the move before it is scrapped, so a stock shortage still leaves the
 * evidence on the draft. A scrap move has no chatter, so the attachment description says who recorded it.
 *
 * Payload: odoo_product_id, product_name, uom, quantity, reason, estimated_value, note, photo_path.
 */
class WasteWriter implements SubmissionWriter
{
    use WritesIdempotently;

    private const MODEL = 'stock.move';

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $p = $submission->payload;
        $outlet = $submission->outlet;
        $ctx = $this->companyContext($submission);

        if (! $outlet->odoo_stock_location_id || ! $outlet->odoo_scrap_location_id) {
            throw new OdooException("Outlet {$outlet->name} needs both an Odoo stock location and a scrap location.");
        }

        $existing = $odoo->searchRead(self::MODEL, [[config('odoo.ref_field'), '=', $this->ref($submission)]], ['id', 'reference', 'state'], 1, $ctx)[0] ?? null;

        $id = $existing ? (int) $existing['id'] : $odoo->create(self::MODEL, array_filter([
            'product_id' => (int) $p['odoo_product_id'],
            'product_uom_qty' => (float) $p['quantity'],
            'quantity' => (float) $p['quantity'],
            'uom_id' => $this->productUom($odoo, (int) $p['odoo_product_id'], $ctx),
            'location_id' => $outlet->odoo_stock_location_id,
            'location_dest_id' => $outlet->odoo_scrap_location_id,
            config('odoo.ref_field') => $this->ref($submission),
            // Many2many command 6: set the tags to exactly these ids.
            'scrap_reason_tag_ids' => ($tag = $this->reasonTag($odoo, $p['reason'] ?? null, $ctx)) ? [[6, 0, [$tag]]] : null,
        ], fn ($v) => $v !== null), $ctx);

        if (($existing['state'] ?? null) !== 'done') {
            if ($p['photo_path'] ?? null) {
                $this->attachPhoto($odoo, $submission, self::MODEL, $id, 'waste', $this->photoDescription($submission), $ctx);
            }

            $result = $odoo->call(self::MODEL, 'action_scrap', [$id], ['context' => $ctx]);

            // Odoo answers with a window action (instead of doing the scrap) when stock is too low.
            if (is_array($result) && isset($result['type'])) {
                throw new OdooException('Stok di Odoo tidak cukup untuk waste ini. Cek stok bahan di outlet lalu kirim ulang.');
            }
        }

        return new OdooResult(self::MODEL, $id, $odoo->call(self::MODEL, 'read', [$id], ['fields' => ['reference'], 'context' => $ctx])[0]['reference'] ?? null);
    }

    /** The Odoo scrap reason tag named like the staff reason; made once when back office has not made it yet. */
    private function reasonTag(OdooGateway $odoo, ?string $reason, array $ctx): ?int
    {
        if (! $reason) {
            return null;
        }

        $found = $odoo->searchRead('stock.scrap.reason.tag', [['name', '=', $reason]], ['id'], 1, $ctx)[0]['id'] ?? null;

        return (int) ($found ?? $odoo->create('stock.scrap.reason.tag', ['name' => $reason], $ctx));
    }

    private function photoDescription(Submission $submission): string
    {
        $p = $submission->payload;
        $who = $submission->staffMember?->name ?? 'staf';
        $at = $submission->created_at->timezone(config('app.display_timezone'))->format('d/m/Y H.i');

        return trim(implode(' ', array_filter([
            trim('Waste '.($p['product_name'] ?? 'bahan').' '.SubmissionSummary::qty($p['quantity'] ?? 0).' '.($p['uom'] ?? '')).', alasan: '.($p['reason'] ?? '-').'.',
            "Dicatat lewat aplikasi KOKI oleh {$who}, {$at} WIB.",
            ($p['note'] ?? null) ? "Catatan: {$p['note']}" : null,
        ])));
    }

    private function productUom(OdooGateway $odoo, int $productId, array $ctx): int
    {
        $uom = $odoo->call('product.product', 'read', [$productId], ['fields' => ['uom_id'], 'context' => $ctx])[0]['uom_id'] ?? null;

        if (! $uom) {
            throw new OdooException("Odoo product {$productId} not found or has no unit.");
        }

        // Many2one fields come back as [id, display name].
        return (int) (is_array($uom) ? $uom[0] : $uom);
    }
}
