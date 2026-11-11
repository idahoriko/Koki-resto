<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * Catat waste -> validated stock.scrap.
 * Payload: odoo_product_id, quantity, reason, estimated_value.
 */
class WasteWriter implements SubmissionWriter
{
    use WritesIdempotently;

    private const MODEL = 'stock.scrap';

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        if ($existing = $this->findExisting($odoo, self::MODEL, $submission)) {
            return $existing;
        }

        $p = $submission->payload;
        $outlet = $submission->outlet;

        if (! $outlet->odoo_stock_location_id) {
            throw new OdooException("Outlet {$outlet->name} has no Odoo stock location configured.");
        }

        $values = array_filter([
            'product_id' => (int) $p['odoo_product_id'],
            'scrap_qty' => (float) $p['quantity'],
            'location_id' => $outlet->odoo_stock_location_id,
            'scrap_location_id' => $outlet->odoo_scrap_location_id,
            config('odoo.ref_field') => $this->ref($submission),
        ], fn ($v) => $v !== null);

        $id = $odoo->create(self::MODEL, $values);
        $odoo->call(self::MODEL, 'action_validate', [[$id]]);

        return new OdooResult(self::MODEL, $id, $this->readName($odoo, self::MODEL, $id));
    }
}
