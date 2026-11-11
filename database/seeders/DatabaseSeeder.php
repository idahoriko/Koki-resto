<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\StaffMember;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Local development data only. Outlet and Odoo ids are examples.
     */
    public function run(): void
    {
        $tenant = Tenant::firstOrCreate(['slug' => 'pt-koki'], ['name' => 'PT Koki']);

        app(CurrentTenant::class)->run($tenant->id, function () use ($tenant) {
            $outlets = collect(['Obonk Solo', 'Obonk Jakarta Buaran'])->map(fn ($name, $i) => Outlet::firstOrCreate(
                ['name' => $name],
                ['brand' => 'Obonk', 'odoo_stock_location_id' => 8 + $i, 'odoo_scrap_location_id' => 16],
            ));

            User::firstOrCreate(['email' => 'backoffice@koki.test'], [
                'tenant_id' => $tenant->id,
                'name' => 'Back Office KOKI',
                'role' => 'back_office',
                'password' => 'password',
                'email_verified_at' => now(),
            ]);

            foreach ([['Dewi', 'kitchen'], ['Andi', 'warehouse']] as [$name, $role]) {
                StaffMember::firstOrCreate(
                    ['outlet_id' => $outlets[0]->id, 'name' => $name],
                    ['role' => $role, 'pin_hash' => '1234'],
                );
            }
        });
    }
}
