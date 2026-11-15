<?php

namespace App\Odoo\Readers;

use App\Models\Outlet;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/** On-hand stock at an outlet's stock location in Odoo (that location only, not its sub-locations). */
class OutletStock
{
    public function __construct(private OdooGateway $odoo) {}

    /**
     * @param  list<int>  $productIds  Odoo product ids
     * @return array<int, float> quantity per product id; 0 when Odoo has no stock record for it
     */
    public function quantities(Outlet $outlet, array $productIds): array
    {
        if (! $outlet->odoo_company_id || ! $outlet->odoo_stock_location_id) {
            throw new OdooException("Outlet {$outlet->name} belum dihubungkan ke perusahaan dan lokasi stok Odoo. Jalankan php artisan odoo:sinkron-outlet.");
        }

        $result = array_fill_keys(array_map('intval', $productIds), 0.0);
        $quants = $this->odoo->searchRead('stock.quant', [
            ['location_id', '=', $outlet->odoo_stock_location_id],
            ['product_id', 'in', array_keys($result)],
        ], ['product_id', 'quantity'], 0, ['allowed_company_ids' => [$outlet->odoo_company_id]]);

        foreach ($quants as $q) {
            // Many2one values come back as [id, display name].
            $id = (int) (is_array($q['product_id']) ? $q['product_id'][0] : $q['product_id']);
            $result[$id] = ($result[$id] ?? 0) + (float) $q['quantity'];
        }

        return $result;
    }
}
