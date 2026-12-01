<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\StaffMember;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

/**
 * Adds a staff member to an outlet with a random 4-digit PIN, shown once. Back office normally does this in the
 * app (/staf-outlet); this command is for a fresh server or when no back office account can sign in.
 * The outlet is looked up inside one tenant only.
 */
class KokiStaf extends Command
{
    protected $signature = 'koki:staf
        {outlet : Nama outlet, mis. "Obonk Solo"}
        {nama : Nama staf yang tampil di tablet}
        {--peran=kitchen : kitchen, warehouse, bar, service, atau lead}
        {--pin-baru : Buat PIN baru untuk staf yang sudah ada}
        {--tenant= : Slug perusahaan, wajib bila ada lebih dari satu}';

    protected $description = 'Tambah staf outlet dengan PIN acak 4 digit (ditampilkan sekali)';

    public function handle(CurrentTenant $current): int
    {
        $role = (string) $this->option('peran');
        if (! array_key_exists($role, StaffMember::ROLES)) {
            $this->error('--peran harus salah satu dari: '.implode(', ', array_keys(StaffMember::ROLES)).'.');

            return self::FAILURE;
        }

        $tenant = $this->option('tenant')
            ? Tenant::where('slug', $this->option('tenant'))->first()
            : (Tenant::count() === 1 ? Tenant::first() : null);
        if (! $tenant) {
            $this->error($this->option('tenant') ? 'Perusahaan tidak ditemukan.' : 'Ada lebih dari satu perusahaan; pilih dengan --tenant=<slug>.');

            return self::FAILURE;
        }

        return $current->run($tenant->id, function () use ($role) {
            $wanted = self::key($this->argument('outlet'));
            $outlet = Outlet::all()->first(fn (Outlet $o) => self::key($o->name) === $wanted);
            if (! $outlet) {
                $this->error('Outlet tidak ditemukan. Pilihan: '.Outlet::orderBy('name')->pluck('name')->implode(', ').'.');

                return self::FAILURE;
            }

            $name = trim($this->argument('nama'));
            $staff = StaffMember::where('outlet_id', $outlet->id)->where('name', $name)->first();
            if ($staff && ! $this->option('pin-baru')) {
                $this->line("{$name} sudah ada di {$outlet->name}. Pakai --pin-baru untuk membuat PIN baru.");

                return self::SUCCESS;
            }

            $staff ??= new StaffMember(['outlet_id' => $outlet->id, 'name' => $name]);
            $staff->fill(['role' => $staff->exists ? $staff->role : $role, 'active' => true]);
            $pin = $staff->newPin();
            $staff->save();

            $this->info("{$name} ({$staff->role}) di {$outlet->name}.");
            $this->warn("PIN: {$pin}");
            $this->line('Berikan PIN ini langsung ke staf; tidak ditampilkan lagi.');

            return self::SUCCESS;
        });
    }

    /** "obonk solo" and "Obonk Solo" give the same key. */
    private static function key(string $name): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($name));
    }
}
