<?php

namespace App\Odoo\Sync;

use App\Models\ExpectedReceipt;
use App\Models\Outlet;
use App\Odoo\OdooGateway;
use App\Support\Quantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Copies the outlet's open receipts from Odoo (incoming transfers of confirmed POs, in the outlet's own
 * company) into expected_receipts, so staff screens are fast and the server knows what was ordered.
 * Each outlet company has one warehouse, so filtering on the company is enough. Run inside the tenant.
 */
class SyncExpectedReceipts
{
    /** "Ready" and "Waiting"; drafts are not confirmed yet and done/cancelled ones are no longer expected. */
    private const OPEN_STATES = ['assigned', 'confirmed'];

    public function __construct(private OdooGateway $odoo) {}

    /** @return int number of open deliveries for the outlet after the sync */
    public function forOutlet(Outlet $outlet): int
    {
        if (! $outlet->odoo_company_id) {
            return 0;
        }

        $ctx = ['allowed_company_ids' => [$outlet->odoo_company_id]];

        $pickings = $this->odoo->searchRead('stock.picking', [
            ['company_id', '=', $outlet->odoo_company_id],
            ['picking_type_code', '=', 'incoming'],
            ['state', 'in', self::OPEN_STATES],
        ], ['name', 'origin', 'partner_id', 'scheduled_date'], 0, $ctx);

        $lines = [];
        if ($pickings) {
            $moves = $this->odoo->searchRead('stock.move', [
                ['picking_id', 'in', array_map(fn ($p) => (int) $p['id'], $pickings)],
                ['state', 'not in', ['done', 'cancel']],
            ], ['picking_id', 'product_id', 'product_uom_qty', 'uom_id'], 0, $ctx);

            foreach ($moves as $m) {
                $lines[self::id($m['picking_id'])][] = [
                    'move_id' => (int) $m['id'],
                    'product_id' => self::id($m['product_id']),
                    'product' => self::label($m['product_id']),
                    'uom' => self::label($m['uom_id']),
                    'ordered' => Quantity::clean($m['product_uom_qty']),
                ];
            }
        }

        $now = now();
        $kept = [];
        foreach ($pickings as $p) {
            if (empty($lines[$p['id']])) {
                continue;
            }

            ExpectedReceipt::updateOrCreate(['odoo_picking_id' => (int) $p['id']], [
                'outlet_id' => $outlet->id,
                'name' => $p['name'],
                'origin' => $p['origin'] ?: null,
                'supplier' => self::label($p['partner_id']),
                // Odoo returns datetimes as UTC strings without a zone.
                'scheduled_at' => $p['scheduled_date'] ? Carbon::parse($p['scheduled_date'], 'UTC') : null,
                'lines' => $lines[$p['id']],
                'synced_at' => $now,
            ]);
            $kept[] = (int) $p['id'];
        }

        // Validated, cancelled, or moved in Odoo. A submission keeps its own copy of the lines.
        ExpectedReceipt::where('outlet_id', $outlet->id)->whereNotIn('odoo_picking_id', $kept)->delete();
        Cache::put(self::cacheKey($outlet->id), $now->toIso8601String(), now()->addDay());

        return count($kept);
    }

    /** When the outlet's list was last refreshed, so staff know whether an empty list is current. */
    public static function lastSyncedAt(int $outletId): ?Carbon
    {
        $at = Cache::get(self::cacheKey($outletId));

        return $at ? Carbon::parse($at) : null;
    }

    private static function cacheKey(int $outletId): string
    {
        return "expected-receipts-synced:{$outletId}";
    }

    /** Many2one values come back as [id, display name]. */
    private static function id(mixed $value): ?int
    {
        return is_array($value) ? (int) $value[0] : ($value ? (int) $value : null);
    }

    private static function label(mixed $value): ?string
    {
        return is_array($value) ? (string) $value[1] : null;
    }
}
