<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * Minta barang -> RFQ draft (purchase.order). Purchasing picks the supplier when approving,
 * so payload.odoo_partner_id is set at approval time.
 * Payload: odoo_partner_id, lines[{odoo_product_id, quantity}], needed_by.
 */
class PurchaseRequestWriter implements SubmissionWriter
{
    use WritesIdempotently;

    private const MODEL = 'purchase.order';

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        if ($existing = $this->findExisting($odoo, self::MODEL, $submission)) {
            return $existing;
        }

        $p = $submission->payload;

        if (empty($p['odoo_partner_id'])) {
            throw new OdooException('Purchase request has no supplier yet; it must be approved by purchasing first.');
        }

        $id = $odoo->create(self::MODEL, [
            'partner_id' => (int) $p['odoo_partner_id'],
            // TODO F2: set picking_type_id to the outlet's incoming operation type so goods arrive at the right outlet.
            config('odoo.ref_field') => $this->ref($submission),
            'order_line' => array_map(fn ($line) => [0, 0, [
                'product_id' => (int) $line['odoo_product_id'],
                'product_qty' => (float) $line['quantity'],
            ]], $p['lines'] ?? []),
        ]);

        return new OdooResult(self::MODEL, $id, $this->readName($odoo, self::MODEL, $id));
    }
}
