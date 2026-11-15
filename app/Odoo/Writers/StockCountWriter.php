<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Odoo\Readers\OutletStock;

/**
 * Hitung stok (approved) -> inventory adjustment in Odoo 20: stock.quant in inventory mode, then
 * action_apply_inventory, which posts one done stock.move per product.
 *
 * Odoo's own count sets an absolute quantity at the moment it is applied. Here approval comes later than the
 * count (POS sales keep consuming stock in between), so the writer applies the difference measured at count
 * time on top of what Odoo has now: target = current + (counted - Odoo stock at count time).
 *
 * Idempotency: the adjustment moves carry inventory_name "Hitung stok APP:<uuid>" (their reference in Odoo);
 * a retry that finds them returns without applying again. Applying is one Odoo transaction for all products.
 *
 * Payload: lines[{odoo_product_id, counted, system_qty, difference}], snapshot_at (see SnapshotStockCount).
 */
class StockCountWriter implements SubmissionWriter
{
    use WritesIdempotently;

    public function __construct(private OutletStock $stock) {}

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $p = $submission->payload;
        $outlet = $submission->outlet;
        $ctx = $this->companyContext($submission);
        $name = 'Hitung stok '.$this->ref($submission);

        if (! isset($p['snapshot_at'])) {
            throw new OdooException('Hitung ini belum punya data stok Odoo saat dihitung, jadi selisihnya tidak bisa diterapkan.');
        }
        if (! $outlet->odoo_stock_location_id) {
            throw new OdooException("Outlet {$outlet->name} belum punya lokasi stok Odoo.");
        }

        $lines = array_values(array_filter($p['lines'], fn ($l) => $l['difference'] != 0));
        if (! $lines) {
            return new OdooResult('stock.move', 0, 'Tidak ada selisih');
        }

        if ($done = $this->adjustments($odoo, $name, $ctx)) {
            return new OdooResult('stock.move', (int) $done[0]['id'], $name);
        }

        $current = $this->stock->quantities($outlet, array_column($lines, 'odoo_product_id'));

        $quantIds = $odoo->call('stock.quant', 'create', [], [
            'vals_list' => array_map(fn ($l) => [
                'product_id' => (int) $l['odoo_product_id'],
                'location_id' => $outlet->odoo_stock_location_id,
                'inventory_quantity' => round($current[$l['odoo_product_id']] + $l['difference'], 3),
            ], $lines),
            'context' => [...$ctx, 'inventory_mode' => true],
        ]);

        $answer = $odoo->call('stock.quant', 'action_apply_inventory', (array) $quantIds, ['context' => [...$ctx, 'inventory_name' => $name]]);
        if (is_array($answer) && isset($answer['type'])) {
            throw new OdooException("Odoo meminta konfirmasi tambahan ({$answer['res_model']}): stok berubah saat hitung diterapkan. Kirim ulang.");
        }

        $done = $this->adjustments($odoo, $name, $ctx)
            ?: throw new OdooException("Odoo tidak mencatat penyesuaian untuk {$name}.");

        return new OdooResult('stock.move', (int) $done[0]['id'], $name);
    }

    private function adjustments(OdooGateway $odoo, string $name, array $ctx): array
    {
        return $odoo->searchRead('stock.move', [['inventory_name', '=', $name]], ['id'], 0, $ctx);
    }
}
