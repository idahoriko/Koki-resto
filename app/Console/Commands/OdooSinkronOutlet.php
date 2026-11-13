<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\Tenant;
use App\Odoo\OdooGateway;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * Links each app outlet to its Odoo 20 companies (operational + "POS …"), warehouse, stock location,
 * and scrap location, matched by name (case and punctuation ignored). Run after companies change in Odoo.
 */
class OdooSinkronOutlet extends Command
{
    protected $signature = 'odoo:sinkron-outlet';

    protected $description = 'Hubungkan outlet aplikasi ke perusahaan, gudang, dan lokasi scrap di Odoo (dicocokkan lewat nama)';

    public function handle(OdooGateway $odoo, CurrentTenant $tenant): int
    {
        $companies = [];
        foreach ($odoo->searchRead('res.company', [], ['name']) as $c) {
            $companies[self::key($c['name'])] = (int) $c['id'];
        }

        $rows = [];
        foreach (Tenant::orderBy('id')->get() as $t) {
            $tenant->run($t->id, function () use ($odoo, $companies, &$rows) {
                foreach (Outlet::orderBy('name')->get() as $outlet) {
                    $rows[] = $this->link($odoo, $companies, $outlet);
                }
            });
        }

        $this->table(['Outlet', 'Perusahaan', 'Perusahaan POS', 'Gudang', 'Lokasi stok', 'Lokasi scrap', 'Status'], $rows);

        return collect($rows)->contains(fn ($r) => $r[6] !== 'OK') ? self::FAILURE : self::SUCCESS;
    }

    private function link(OdooGateway $odoo, array $companies, Outlet $outlet): array
    {
        $companyId = $companies[self::key($outlet->name)] ?? null;
        if (! $companyId) {
            return [$outlet->name, '-', '-', '-', '-', '-', 'Perusahaan dengan nama ini tidak ditemukan di Odoo'];
        }

        try {
            $ctx = ['allowed_company_ids' => [$companyId]];
            $warehouse = $odoo->searchRead('stock.warehouse', [['company_id', '=', $companyId]], ['lot_stock_id'], 1, $ctx)[0] ?? null;
            // Odoo 20 computes res.company.scrap_location_id as the company's first "inventory" location, which is
            // "Inventory adjustment". Use the location named "Scrap" so waste stays apart from count differences.
            $scrap = $odoo->searchRead('stock.location', [['company_id', '=', $companyId], ['usage', '=', 'inventory'], ['name', '=', 'Scrap']], ['id'], 1, $ctx)[0]['id']
                ?? $odoo->call('res.company', 'read', [$companyId], ['fields' => ['scrap_location_id'], 'context' => $ctx])[0]['scrap_location_id'] ?? null;

            $values = [
                'odoo_company_id' => $companyId,
                'odoo_pos_company_id' => $companies[self::key('POS '.$outlet->name)] ?? null,
                'odoo_warehouse_id' => $warehouse['id'] ?? null,
                'odoo_stock_location_id' => self::id($warehouse['lot_stock_id'] ?? null),
                'odoo_scrap_location_id' => self::id($scrap),
            ];
            $outlet->forceFill($values)->save();

            $missing = array_keys(array_filter($values, fn ($v, $k) => $v === null && $k !== 'odoo_pos_company_id', ARRAY_FILTER_USE_BOTH));
            $status = $missing ? 'Belum lengkap: '.implode(', ', $missing) : 'OK';

            return [$outlet->name, ...array_map(fn ($v) => $v ?? '-', array_values($values)), $status];
        } catch (Throwable $e) {
            return [$outlet->name, $companyId, '-', '-', '-', '-', 'Gagal: '.mb_strimwidth($e->getMessage(), 0, 80, '…')];
        }
    }

    /** "Bebek H. Slamet Kartini" and "BEBEK H.SLAMET KARTINI" give the same key. */
    private static function key(string $name): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($name));
    }

    /** Many2one values come back as [id, display name]. */
    private static function id(mixed $value): ?int
    {
        return is_array($value) ? (int) $value[0] : ($value ? (int) $value : null);
    }
}
