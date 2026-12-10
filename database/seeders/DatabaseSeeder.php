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
use Database\Seeders\Data\ObonkMenu;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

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

            // Example restaurant menu (the Obonk Solo e-menu 2025, Obonk and Senyawa) and tables for the first two Obonk
            // outlets, as `odoo:sinkron-menu` copies them from an Odoo restaurant cashier that shows prices before PB1 10%,
            // like the printed e-menu (the draft cashier on staging does the same).
            $categories = collect(ObonkMenu::categories())->mapWithKeys(fn ($c, $i) => [
                $c['name'] => MenuCategory::updateOrCreate(['odoo_pos_category_id' => $i + 1], ['name' => $c['name'], 'sequence' => $i + 1, 'station' => $c['station'], 'active' => true]),
            ]);
            MenuCategory::whereNotIn('id', $categories->pluck('id'))->update(['active' => false]);
            foreach ($outlets->take(2) as $o => $outlet) {
                $outlet->forceFill(['pos_tax_included' => false, 'qr_ordering' => true])->save();
                $ids = [];
                foreach (ObonkMenu::items() as $seq => $item) {
                    $odooId = 2001 + $seq;
                    $ids[] = $odooId;
                    $options = array_map(fn ($option) => [...$option, 'values' => array_map(
                        fn ($v) => [...$v, 'display_extra' => $v['price_extra']], $option['values'],
                    )], $item['options']);
                    MenuItem::updateOrCreate(['outlet_id' => $outlet->id, 'odoo_product_id' => $odooId], [
                        'odoo_template_id' => $odooId, 'menu_category_id' => $categories[$item['category']]->id, 'name' => $item['name'],
                        'description' => $item['description'], 'price' => $item['price'], 'display_price' => $item['price'],
                        'sequence' => $seq, 'active' => true, 'options' => $options,
                        'taxes' => [['id' => 1, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]],
                    ]);
                }
                MenuItem::where('outlet_id', $outlet->id)->whereNotIn('odoo_product_id', $ids)->update(['active' => false]);
                foreach (range(1, 8) as $n) {
                    DiningTable::firstOrCreate(['outlet_id' => $outlet->id, 'odoo_table_id' => $o * 100 + $n], [
                        'odoo_floor_id' => $o + 1, 'floor_name' => 'Lantai 1', 'number' => $n, 'seats' => 4, 'qr_code' => DiningTable::newQrCode(),
                    ]);
                }
            }

            foreach ([['Dewi', 'kitchen'], ['Andi', 'warehouse'], ['Budi', 'lead']] as [$name, $role]) {
                StaffMember::firstOrCreate(
                    ['outlet_id' => $outlets[0]->id, 'name' => $name],
                    ['role' => $role, 'pin_hash' => '1234'],
                );
            }
        });

        // Category photos on the guest menu, cut from the Obonk Solo e-menu 2025 (left alone once back office changes them).
        Artisan::call('koki:foto-menu');
        // Ojol prices of the first Obonk outlet (Obonk Solo), from the Odoo 12 pricelists.
        Artisan::call('koki:harga-ojol', ['outlet' => KokiSiapkan::OUTLETS[0][0]]);
    }
}
