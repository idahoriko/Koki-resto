<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The secret address an outlet's Odoo cashier reads table statuses from (resto_bridge, system parameter
 * resto_bridge.status_url). Made once; --baru replaces it, after which the cashier needs the new one.
 */
class KokiAlamatKasir extends Command
{
    protected $signature = 'koki:alamat-kasir
        {outlet : Nama atau id outlet, mis. "Obonk Solo"}
        {--baru : Ganti alamat lama (kasir perlu alamat baru)}
        {--tenant= : Slug perusahaan, wajib bila ada lebih dari satu}';

    protected $description = 'Tampilkan alamat status meja untuk kasir Odoo outlet (resto_bridge)';

    public function handle(CurrentTenant $current): int
    {
        $tenant = $this->option('tenant')
            ? Tenant::where('slug', $this->option('tenant'))->first()
            : (Tenant::count() === 1 ? Tenant::first() : null);
        if (! $tenant) {
            $this->error($this->option('tenant') ? 'Perusahaan tidak ditemukan.' : 'Ada lebih dari satu perusahaan; pilih dengan --tenant=<slug>.');

            return self::FAILURE;
        }

        return $current->run($tenant->id, function () {
            $wanted = (string) $this->argument('outlet');
            $key = fn (string $s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s));
            $outlet = Outlet::all()->first(fn (Outlet $o) => (string) $o->id === $wanted || $key($o->name) === $key($wanted));
            if (! $outlet) {
                $this->error('Outlet tidak ditemukan. Pilihan: '.Outlet::orderBy('name')->pluck('name')->implode(', ').'.');

                return self::FAILURE;
            }
            if (! $outlet->pos_screen_token || $this->option('baru')) {
                $outlet->forceFill(['pos_screen_token' => Str::random(40)])->save();
            }
            $this->line("{$outlet->name}: ".url("/kasir/{$outlet->pos_screen_token}/meja"));

            return self::SUCCESS;
        });
    }
}
