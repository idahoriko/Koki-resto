<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * First setup on a server: PT Koki, its active outlets (names match the Odoo companies so
 * `odoo:sinkron-outlet` can link them) and a back office account with a random password shown once.
 * Safe to run again; also used to add another back office account. Never use the seeder on a server:
 * it holds well-known example passwords and PINs.
 */
class KokiSiapkan extends Command
{
    /** Active outlets (Obonk Batam closed), from the company structure decision in docs/rencana-lapisan-input-odoo.md. */
    public const OUTLETS = [
        ['Obonk Solo', 'Obonk'], ['Obonk Bali', 'Obonk'], ['Obonk Buaran', 'Obonk'], ['Obonk Jatiwaringin', 'Obonk'],
        ['Bebek H. Slamet Jatiwaringin', 'Bebek H. Slamet'], ['Bebek H. Slamet Buaran', 'Bebek H. Slamet'],
        ['Bebek H. Slamet Kartini', 'Bebek H. Slamet'],
    ];

    private const ROLES = ['admin', 'back_office'];

    protected $signature = 'koki:siapkan
        {--email= : Email akun back office}
        {--nama=Admin KOKI : Nama yang tampil}
        {--peran=admin : admin atau back_office}';

    protected $description = 'Siapkan PT Koki, outlet, dan akun back office (password acak, ditampilkan sekali)';

    public function handle(CurrentTenant $current): int
    {
        $email = strtolower(trim((string) $this->option('email')));
        $role = (string) $this->option('peran');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Isi --email dengan alamat email yang benar.');

            return self::FAILURE;
        }
        if (! in_array($role, self::ROLES, true)) {
            $this->error('--peran harus salah satu dari: '.implode(', ', self::ROLES).'.');

            return self::FAILURE;
        }

        $password = null;
        DB::transaction(function () use ($current, $email, $role, &$password) {
            $tenant = Tenant::firstOrCreate(['slug' => 'pt-koki'], ['name' => 'PT Koki']);

            $current->run($tenant->id, function () {
                foreach (self::OUTLETS as [$name, $brand]) {
                    Outlet::firstOrCreate(['name' => $name], ['brand' => $brand]);
                }
            });

            if (User::where('email', $email)->exists()) {
                return;
            }

            $password = Str::password(20, symbols: false);
            $user = new User(['tenant_id' => $tenant->id, 'name' => $this->option('nama'), 'email' => $email, 'role' => $role, 'password' => $password]);
            $user->email_verified_at = now();
            $user->save();
        });

        $this->info('PT Koki dan '.count(self::OUTLETS).' outlet siap.');

        if ($password === null) {
            $this->line("Akun {$email} sudah ada; password tidak diubah.");
        } else {
            $this->line("Akun {$email} ({$role}) dibuat.");
            $this->warn("Password sementara: {$password}");
            $this->line('Simpan sekarang (tidak ditampilkan lagi), lalu ganti lewat menu Settings setelah masuk.');
        }

        $this->line('Berikutnya: php artisan odoo:sinkron-outlet, lalu sinkron produk, supplier, dan penerimaan.');

        return self::SUCCESS;
    }
}
