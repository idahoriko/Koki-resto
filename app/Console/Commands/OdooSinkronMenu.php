<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Odoo\Sync\SyncMenu;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/** Refreshes each outlet's menu, prices, options and tables from its Odoo restaurant cashier. Scheduled in routes/console.php. */
class OdooSinkronMenu extends Command
{
    protected $signature = 'odoo:sinkron-menu';

    protected $description = 'Salin menu, harga, pilihan, dan meja kasir restoran Odoo per outlet';

    public function handle(SyncMenu $sync, CurrentTenant $tenant): int
    {
        // The fake driver forgets everything between processes, so a sync would find no cashier at all.
        if (config('odoo.driver') === 'fake') {
            $this->warn('ODOO_DRIVER masih "fake": menu tidak disinkron.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach (Tenant::orderBy('id')->get() as $t) {
            try {
                $result = $tenant->run($t->id, fn () => $sync->forTenant());
                $this->line("{$t->name}: {$result['items']} menu, {$result['tables']} meja");
                foreach ($result['warnings'] as $warning) {
                    $this->warn("  {$warning}");
                }
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$t->name}: gagal, ".mb_strimwidth($e->getMessage(), 0, 160, '…'));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
