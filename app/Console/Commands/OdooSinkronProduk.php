<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Odoo\Sync\SyncProducts;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/** Refreshes the product list, units and costs staff screens use. Scheduled hourly in routes/console.php. */
class OdooSinkronProduk extends Command
{
    protected $signature = 'odoo:sinkron-produk';

    protected $description = 'Salin produk yang distok dari Odoo (nama, satuan, kategori, biaya per perusahaan outlet)';

    public function handle(SyncProducts $sync, CurrentTenant $tenant): int
    {
        // The fake driver forgets everything between processes, so a sync would only switch the catalog off.
        if (config('odoo.driver') === 'fake') {
            $this->warn('ODOO_DRIVER masih "fake": produk tidak disinkron.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach (Tenant::orderBy('id')->get() as $t) {
            try {
                $this->line("{$t->name}: {$tenant->run($t->id, fn () => $sync->forTenant())} produk");
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$t->name}: gagal, ".mb_strimwidth($e->getMessage(), 0, 160, '…'));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
