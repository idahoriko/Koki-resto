<?php

namespace Database\Seeders;

use App\Console\Commands\KokiSiapkan;
use App\Models\DiningTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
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
     * Local development data only: example Odoo ids and well-known passwords and PINs.
     * Never run on a server; use `php artisan koki:siapkan` and `koki:staf` there.
     */
    public function run(): void
    {
        $tenant = Tenant::firstOrCreate(['slug' => 'pt-koki'], ['name' => 'PT Koki']);

        app(CurrentTenant::class)->run($tenant->id, function () use ($tenant) {
            // Active outlets (Obonk Batam closed). Names match the Odoo companies so
            // `php artisan odoo:sinkron-outlet` can link them. With the fake Odoo driver,
            // example Odoo ids are filled in so the local flow works without a server.
            $fake = config('odoo.driver') === 'fake';
            $outlets = collect(KokiSiapkan::OUTLETS)->map(fn ($o, $i) => Outlet::firstOrCreate(['name' => $o[0]], ['brand' => $o[1]] + ($fake ? [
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

            // Example restaurant menu and tables for the first two Obonk outlets, as `odoo:sinkron-menu` copies them
            // from an Odoo restaurant cashier (Rp, PB1 10% added like a cashier showing tax-included prices).
            $categories = collect([[1, 'Steak', 'dapur'], [2, 'Snack', 'dapur'], [3, 'Minuman', 'bar']])->mapWithKeys(fn ($c) => [
                $c[1] => MenuCategory::firstOrCreate(['odoo_pos_category_id' => $c[0]], ['name' => $c[1], 'sequence' => $c[0], 'station' => $c[2]]),
            ]);
            $value = fn (int $id, string $name, int $extra = 0) => ['id' => $id, 'name' => $name, 'price_extra' => $extra, 'display_extra' => intdiv($extra * 11, 10)];
            $doneness = ['attribute_id' => 1, 'name' => 'Kematangan', 'display_type' => 'radio', 'values' => [
                $value(1, 'Medium Rare'), $value(2, 'Medium'), $value(3, 'Well Done'),
            ]];
            $sauce = ['attribute_id' => 2, 'name' => 'Saus', 'display_type' => 'radio', 'values' => [
                $value(4, 'BBQ'), $value(5, 'Mushroom'), $value(6, 'Black Pepper', 5000),
            ]];
            foreach ($outlets->take(2) as $o => $outlet) {
                $outlet->forceFill(['pos_tax_included' => true])->save();
                foreach ([
                    [1001, 'Sirloin Wagyu', 'Steak', 179000, [$doneness, $sauce]],
                    [1002, 'Tenderloin Lokal', 'Steak', 145000, [$doneness, $sauce]],
                    [1003, 'Chicken Steak', 'Steak', 65000, [$sauce]],
                    [1004, 'French Fries', 'Snack', 30000, []],
                    [1005, 'Teh Manis Es', 'Minuman', 10000, []],
                    [1006, 'Jus Jeruk', 'Minuman', 25000, []],
                ] as $seq => [$odooId, $name, $category, $price, $options]) {
                    MenuItem::updateOrCreate(['outlet_id' => $outlet->id, 'odoo_product_id' => $odooId], [
                        'odoo_template_id' => $odooId, 'menu_category_id' => $categories[$category]->id, 'name' => $name,
                        'price' => $price, 'display_price' => intdiv($price * 11, 10), 'sequence' => $seq, 'active' => true,
                        'taxes' => [['id' => 1, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]], 'options' => $options,
                    ]);
                }
                foreach (range(1, 8) as $n) {
                    DiningTable::firstOrCreate(['outlet_id' => $outlet->id, 'odoo_table_id' => $o * 100 + $n], [
                        'odoo_floor_id' => $o + 1, 'floor_name' => 'Lantai 1', 'number' => $n, 'seats' => 4, 'qr_code' => DiningTable::newQrCode(),
                    ]);
                }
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
