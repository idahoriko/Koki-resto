<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\Tenant;
use App\Recipes\ImportRecipes;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

/**
 * Loads a recipe book made by tools/resep/baca_resep.py out of back office's standard recipe Excel: into the named
 * outlets (one book can serve several, e.g. Bebek H. Slamet), or into the tenant's central kitchen. Running again
 * follows the file and keeps what back office set per recipe. "-" reads the file from standard input (server).
 */
class KokiImporResep extends Command
{
    protected $signature = 'koki:impor-resep
        {file : JSON dari tools/resep/baca_resep.py, atau - untuk membaca dari input}
        {--outlet=* : Nama outlet yang memakai resep ini (boleh beberapa)}
        {--dapur-pusat : Impor sebagai resep produksi dapur pusat}
        {--tenant= : Nama tenant, bila nama outlet ada di lebih dari satu tenant atau untuk dapur pusat}';

    protected $description = 'Impor standar resep (food cost) ke outlet atau dapur pusat';

    public function handle(CurrentTenant $current, ImportRecipes $import): int
    {
        $file = $this->argument('file');
        $book = json_decode((string) @file_get_contents($file === '-' ? 'php://stdin' : $file), true);
        if (! is_array($book['recipes'] ?? null)) {
            $this->error("{$file} tidak ditemukan atau bukan keluaran baca_resep.py.");

            return self::FAILURE;
        }
        $tenantName = $this->option('tenant');
        $tenant = $tenantName ? Tenant::where('name', $tenantName)->first() : null;
        if ($tenantName && ! $tenant) {
            $this->error("Tenant {$tenantName} tidak ditemukan.");

            return self::FAILURE;
        }

        $targets = [];
        foreach ($this->option('outlet') as $name) {
            $outlets = Outlet::withoutTenancy()->where('name', $name)->when($tenant, fn ($q) => $q->where('tenant_id', $tenant->id))->get();
            if ($outlets->isEmpty()) {
                $this->error("Outlet {$name} tidak ditemukan.");

                return self::FAILURE;
            }
            if ($outlets->count() > 1) {
                $this->error("Outlet {$name} ada di lebih dari satu tenant: sebutkan --tenant.");

                return self::FAILURE;
            }
            $targets[] = [$outlets->first()->tenant_id, $outlets->first()];
        }
        if ($this->option('dapur-pusat')) {
            $tenant ??= Tenant::count() === 1 ? Tenant::first() : null;
            if (! $tenant) {
                $this->error('Sebutkan --tenant untuk dapur pusat.');

                return self::FAILURE;
            }
            $targets[] = [$tenant->id, null];
        }
        if (! $targets) {
            $this->error('Sebutkan --outlet atau --dapur-pusat.');

            return self::FAILURE;
        }

        foreach ($targets as [$tenantId, $outlet]) {
            $count = $current->run($tenantId, fn () => $import->import($book, $outlet ? Outlet::find($outlet->id) : null));
            $this->info(($outlet?->name ?? 'Dapur pusat').": {$count['created']} resep baru, {$count['updated']} diperbarui, {$count['removed']} dihapus.");
        }

        return self::SUCCESS;
    }
}
