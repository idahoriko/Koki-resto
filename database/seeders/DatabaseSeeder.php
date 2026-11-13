<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\Product;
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
            // Active outlets (Obonk Batam closed). Names match the Odoo companies so
            // `php artisan odoo:sinkron-outlet` can link them. With the fake Odoo driver,
            // example Odoo ids are filled in so the local flow works without a server.
            $fake = config('odoo.driver') === 'fake';
            $outlets = collect([
                ['Obonk Solo', 'Obonk'], ['Obonk Bali', 'Obonk'], ['Obonk Buaran', 'Obonk'], ['Obonk Jatiwaringin', 'Obonk'],
                ['Bebek H. Slamet Jatiwaringin', 'Bebek H. Slamet'], ['Bebek H. Slamet Buaran', 'Bebek H. Slamet'],
                ['Bebek H. Slamet Kartini', 'Bebek H. Slamet'],
            ])->map(fn ($o, $i) => Outlet::firstOrCreate(['name' => $o[0]], ['brand' => $o[1]] + ($fake ? [
                'odoo_company_id' => 2 + $i, 'odoo_stock_location_id' => 8 + $i, 'odoo_scrap_location_id' => 16,
            ] : [])));

            User::firstOrCreate(['email' => 'backoffice@koki.test'], [
                'tenant_id' => $tenant->id,
                'name' => 'Back Office KOKI',
                'role' => 'back_office',
                'password' => 'password',
                'email_verified_at' => now(),
            ]);

            // Example catalog. In production this is synced from Odoo (product id, unit, cost).
            foreach ([
                [101, 'Tenderloin', 'kg', 185000, 'Daging'],
                [102, 'Sirloin', 'kg', 160000, 'Daging'],
                [103, 'Iga sapi (ribs)', 'kg', 140000, 'Daging'],
                [104, 'Dada ayam', 'kg', 52000, 'Daging'],
                [201, 'Saus BBQ Obonk', 'L', 68000, 'Saus'],
                [202, 'Saus lada hitam', 'L', 61000, 'Saus'],
                [301, 'Kentang beku', 'kg', 32000, 'Sayur & umbi'],
                [302, 'Selada', 'kg', 28000, 'Sayur & umbi'],
                [401, 'Mentega', 'kg', 120000, 'Lainnya'],
            ] as [$odooId, $name, $uom, $cost, $category]) {
                Product::updateOrCreate(['odoo_product_id' => $odooId], [
                    'name' => $name, 'uom' => $uom, 'unit_cost' => $cost, 'category' => $category,
                ]);
            }

            foreach ([['Dewi', 'kitchen'], ['Andi', 'warehouse']] as [$name, $role]) {
                StaffMember::firstOrCreate(
                    ['outlet_id' => $outlets[0]->id, 'name' => $name],
                    ['role' => $role, 'pin_hash' => '1234'],
                );
            }
        });
    }
}
