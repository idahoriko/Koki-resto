<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Odoo\Sync\CheckTableBills;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/** Records dishes deleted or lowered straight in the Odoo cashier, without a manager's PIN. Scheduled in routes/console.php. */
class OdooCekTagihan extends Command
{
    protected $signature = 'odoo:cek-tagihan';

    protected $description = 'Catat menu yang dihapus atau dikurangi langsung di kasir Odoo (tanpa persetujuan)';

    public function handle(CheckTableBills $check, CurrentTenant $tenant): int
    {
        if (config('odoo.driver') === 'fake') {
            $this->warn('ODOO_DRIVER masih "fake": tagihan tidak dicek.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach (Tenant::orderBy('id')->get() as $t) {
            try {
                $found = $tenant->run($t->id, fn () => $check->forTenant());
                $this->line("{$t->name}: {$found} menu dihapus/dikurangi langsung di kasir");
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$t->name}: gagal, ".mb_strimwidth($e->getMessage(), 0, 160, '…'));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
