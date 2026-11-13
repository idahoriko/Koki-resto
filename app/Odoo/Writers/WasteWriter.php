<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * Catat waste -> scrap in Odoo 20.
 *
 * Odoo 20 removed the stock.scrap model: a scrap is a stock.move from the outlet's stock location to its
 * scrap location, finished with stock.move.action_scrap (which marks it is_scrap and done).
 * JSON-2 runs every call in its own transaction, so a crash can leave a draft move behind. A retry finds
 * that move by its reference and finishes it instead of creating a second one.
 *
 * Payload: odoo_product_id, quantity, reason, estimated_value.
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

        $id = $existing ? (int) $existing['id'] : $odoo->create(self::MODEL, [
            'product_id' => (int) $p['odoo_product_id'],
            'product_uom_qty' => (float) $p['quantity'],
            'quantity' => (float) $p['quantity'],
            'uom_id' => $this->productUom($odoo, (int) $p['odoo_product_id'], $ctx),
            'location_id' => $outlet->odoo_stock_location_id,
            'location_dest_id' => $outlet->odoo_scrap_location_id,
            config('odoo.ref_field') => $this->ref($submission),
        ], $ctx);

        if (($existing['state'] ?? null) !== 'done') {
            $result = $odoo->call(self::MODEL, 'action_scrap', [$id], ['context' => $ctx]);

            // Odoo answers with a window action (instead of doing the scrap) when stock is too low.
            if (is_array($result) && isset($result['type'])) {
                throw new OdooException('Stok di Odoo tidak cukup untuk waste ini. Cek stok bahan di outlet lalu kirim ulang.');
            }
        }

        return new OdooResult(self::MODEL, $id, $odoo->call(self::MODEL, 'read', [$id], ['fields' => ['reference'], 'context' => $ctx])[0]['reference'] ?? null);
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
