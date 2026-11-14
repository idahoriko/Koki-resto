<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\Tenant;
use App\Odoo\Sync\SyncExpectedReceipts;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * Refreshes the list of deliveries each outlet is waiting for (open Odoo receipts). Scheduled every few
 * minutes in routes/console.php; safe to run by hand after purchasing confirms a PO.
 */
class OdooSinkronPenerimaan extends Command
{
    protected $signature = 'odoo:sinkron-penerimaan';

    protected $description = 'Salin kiriman yang ditunggu tiap outlet (penerimaan Odoo yang masih terbuka)';

    public function handle(SyncExpectedReceipts $sync, CurrentTenant $tenant): int
    {
        // The fake driver forgets everything between processes, so a sync would only empty the list.
        if (config('odoo.driver') === 'fake') {
            $this->warn('ODOO_DRIVER masih "fake": daftar kiriman tidak disinkron.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach (Tenant::orderBy('id')->get() as $t) {
            $tenant->run($t->id, function () use ($sync, &$failed) {
                foreach (Outlet::whereNotNull('odoo_company_id')->orderBy('name')->get() as $outlet) {
                    try {
                        $this->line("{$outlet->name}: {$sync->forOutlet($outlet)} kiriman ditunggu");
                    } catch (Throwable $e) {
                        $failed++;
                        $this->error("{$outlet->name}: gagal, ".mb_strimwidth($e->getMessage(), 0, 160, '…'));
                    }
                }
            });
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
