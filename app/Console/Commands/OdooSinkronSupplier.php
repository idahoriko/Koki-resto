<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Odoo\Sync\SyncSuppliers;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/** Refreshes the supplier list purchasing picks from when approving a request. Scheduled hourly in routes/console.php. */
class OdooSinkronSupplier extends Command
{
    protected $signature = 'odoo:sinkron-supplier';

    protected $description = 'Salin daftar supplier dari Odoo (partner dengan supplier_rank > 0) per perusahaan outlet';

    public function handle(SyncSuppliers $sync, CurrentTenant $tenant): int
    {
        // The fake driver forgets everything between processes, so a sync would only empty the list.
        if (config('odoo.driver') === 'fake') {
            $this->warn('ODOO_DRIVER masih "fake": daftar supplier tidak disinkron.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach (Tenant::orderBy('id')->get() as $t) {
            try {
                $this->line("{$t->name}: {$tenant->run($t->id, fn () => $sync->forTenant())} supplier");
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$t->name}: gagal, ".mb_strimwidth($e->getMessage(), 0, 160, '…'));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
