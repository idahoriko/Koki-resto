<?php

use App\Models\DiningTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OptionGroup;
use App\Models\OptionValue;
use App\Models\Outlet;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\SyncMenu;
use App\Tenancy\CurrentTenant;

// odoo:sinkron-menu copies each outlet's restaurant POS (Odoo pos.config) into the app: POS categories, the menu
// with the price of the cashier's pricelist and its taxes, the no-variant options (doneness, sauce), and the tables.
// Odoo stays the source of truth; the app only shows the menu to guests and, later, sends lines to the table's bill.

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['pos.config'] = [
        1 => ['id' => 1, 'name' => 'POS OBONK SOLO', 'company_id' => [34, 'POS OBONK SOLO'], 'module_pos_restaurant' => true,
            'active' => true, 'pricelist_id' => [2, 'Harga Obonk Solo (IDR)'], 'iface_tax_included' => 'total',
            'limit_categories' => false, 'iface_available_categ_ids' => []],
    ];
    $this->odoo->records['pos.category'] = [
        4 => ['id' => 4, 'name' => 'Steak', 'sequence' => 1],
        5 => ['id' => 5, 'name' => 'Snack', 'sequence' => 2],
        6 => ['id' => 6, 'name' => 'Minuman', 'sequence' => 3],
    ];
    $menu = ['company_id' => false, 'available_in_pos' => true, 'sale_ok' => true, 'type' => 'consu', 'taxes_id' => [23]];
    $this->odoo->records['product.product'] = [
        101 => ['id' => 101, 'display_name' => 'Sirloin Wagyu', 'product_tmpl_id' => [201, 'Sirloin Wagyu'], 'lst_price' => 185000,
            'pos_categ_ids' => [4], 'categ_id' => [10, 'Menu / Steak']] + $menu,
        104 => ['id' => 104, 'display_name' => 'French Fries', 'product_tmpl_id' => [204, 'French Fries'], 'lst_price' => 30000,
            'pos_categ_ids' => [5], 'categ_id' => [11, 'Menu / Snack']] + $menu,
        106 => ['id' => 106, 'display_name' => 'Teh Manis Es', 'product_tmpl_id' => [206, 'Teh Manis Es'], 'lst_price' => 12000,
            'pos_categ_ids' => [6], 'categ_id' => [12, 'Menu / Minuman']] + $menu,
        107 => ['id' => 107, 'display_name' => '[KS] Kopi Susu', 'product_tmpl_id' => [207, 'Kopi Susu'], 'lst_price' => 22000,
            'pos_categ_ids' => [6], 'categ_id' => [12, 'Menu / Minuman']] + $menu,
        109 => ['id' => 109, 'display_name' => 'Paket Chicken + Minum', 'product_tmpl_id' => [209, 'Paket Chicken + Minum'], 'lst_price' => 70000,
            'pos_categ_ids' => [4], 'categ_id' => [10, 'Menu / Steak'], 'type' => 'combo'] + $menu,
        110 => ['id' => 110, 'display_name' => 'Service Fee', 'product_tmpl_id' => [210, 'Service Fee'], 'lst_price' => 0,
            'pos_categ_ids' => [], 'categ_id' => [3, 'Services'], 'type' => 'service', 'taxes_id' => []] + $menu,
    ];
    $this->odoo->records['product.category'] = [
        10 => ['id' => 10, 'name' => 'Steak', 'parent_path' => '1/9/10/'],
        11 => ['id' => 11, 'name' => 'Snack', 'parent_path' => '1/9/11/'],
        12 => ['id' => 12, 'name' => 'Minuman', 'parent_path' => '1/9/12/'],
        9 => ['id' => 9, 'name' => 'Menu', 'parent_path' => '1/9/'],
    ];
    $rule = ['pricelist_id' => [2, 'Harga Obonk Solo (IDR)'], 'base' => 'list_price', 'min_quantity' => 0, 'date_start' => false,
        'date_end' => false, 'product_tmpl_id' => false, 'product_id' => false, 'categ_id' => false, 'fixed_price' => 0,
        'price_discount' => 0, 'price_round' => 0, 'price_surcharge' => 0, 'price_min_margin' => 0, 'price_max_margin' => 0];
    $this->odoo->records['product.pricelist.item'] = [
        1 => ['id' => 1, 'applied_on' => '1_product', 'compute_price' => 'fixed', 'fixed_price' => 179000, 'product_tmpl_id' => [201, 'Sirloin Wagyu']] + $rule,
        // 10% off everything under "Menu" (Snack is a child category).
        2 => ['id' => 2, 'applied_on' => '2_product_category', 'compute_price' => 'discount', 'price_discount' => 10, 'categ_id' => [9, 'Menu']] + $rule,
        // A promotion that already ended.
        3 => ['id' => 3, 'applied_on' => '1_product', 'compute_price' => 'fixed', 'fixed_price' => 1000, 'product_tmpl_id' => [206, 'Teh Manis Es'],
            'date_end' => now()->subDay()->format('Y-m-d H:i:s')] + $rule,
        4 => ['id' => 4, 'applied_on' => '0_product_variant', 'compute_price' => 'fixed', 'fixed_price' => 10000, 'product_id' => [106, 'Teh Manis Es']] + $rule,
        // Based on another pricelist: not something the app computes.
        5 => ['id' => 5, 'applied_on' => '1_product', 'compute_price' => 'discount', 'base' => 'pricelist', 'price_discount' => 5,
            'product_tmpl_id' => [207, 'Kopi Susu']] + $rule,
    ];
    $this->odoo->records['account.tax'] = [
        23 => ['id' => 23, 'name' => 'PB1 10%', 'amount' => 10, 'amount_type' => 'percent', 'price_include' => false],
    ];
    $this->odoo->records['product.attribute'] = [
        8 => ['id' => 8, 'name' => 'Kematangan', 'display_type' => 'radio', 'create_variant' => 'no_variant'],
        9 => ['id' => 9, 'name' => 'Saus', 'display_type' => 'radio', 'create_variant' => 'no_variant'],
    ];
    $this->odoo->records['product.template.attribute.line'] = [
        6 => ['id' => 6, 'product_tmpl_id' => [201, 'Sirloin Wagyu'], 'attribute_id' => [8, 'Kematangan'], 'product_template_value_ids' => [16, 17, 18], 'sequence' => 10],
        7 => ['id' => 7, 'product_tmpl_id' => [201, 'Sirloin Wagyu'], 'attribute_id' => [9, 'Saus'], 'product_template_value_ids' => [19, 20, 21, 22], 'sequence' => 11],
    ];
    $ptav = fn (int $id, int $line, string $name, float $extra = 0, bool $active = true) => [
        'id' => $id, 'name' => $name, 'price_extra' => $extra, 'ptav_active' => $active, 'attribute_line_id' => [$line, ''], 'sequence' => $id,
        'product_attribute_value_id' => [$id + 100, $name],
    ];
    $this->odoo->records['product.template.attribute.value'] = [
        16 => $ptav(16, 6, 'Medium Rare'), 17 => $ptav(17, 6, 'Medium'), 18 => $ptav(18, 6, 'Well Done'),
        19 => $ptav(19, 7, 'BBQ'), 20 => $ptav(20, 7, 'Mushroom'), 21 => $ptav(21, 7, 'Black Pepper', 5000), 22 => $ptav(22, 7, 'Keju', 0, false),
    ];
    $this->odoo->records['restaurant.floor'] = [
        2 => ['id' => 2, 'name' => 'Lantai 1', 'pos_config_ids' => [1], 'active' => true, 'sequence' => 1],
    ];
    $this->odoo->records['restaurant.table'] = [
        11 => ['id' => 11, 'floor_id' => [2, 'Lantai 1'], 'table_number' => 1, 'seats' => 4, 'active' => true],
        12 => ['id' => 12, 'floor_id' => [2, 'Lantai 1'], 'table_number' => 2, 'seats' => 2, 'active' => true],
        13 => ['id' => 13, 'floor_id' => [2, 'Lantai 1'], 'table_number' => 3, 'seats' => 6, 'active' => true],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->tenant = app(CurrentTenant::class);
    $this->solo = $this->t['outlet'];
    $this->solo->forceFill(['name' => 'Obonk Solo', 'odoo_pos_company_id' => 34])->save();
});

function syncMenu($test): array
{
    return $test->tenant->run($test->t['tenant']->id, fn () => app(SyncMenu::class)->forTenant());
}

function menuItem(int $odooId): MenuItem
{
    return MenuItem::withoutTenancy()->where('odoo_product_id', $odooId)->sole();
}

it('copies the description guests read under each dish', function () {
    $this->odoo->records['product.product'][101]['public_description'] = '<p>Daging wagyu bagian has luar,&nbsp;dibakar.</p><p>Pilih saus.</p>';
    $this->odoo->records['product.product'][101]['description_sale'] = 'Tidak dipakai';
    $this->odoo->records['product.product'][104]['public_description'] = '<p><br></p>';
    $this->odoo->records['product.product'][104]['description_sale'] = 'Kentang goreng renyah.';
    $this->odoo->records['product.product'][106]['public_description'] = false;
    $this->odoo->records['product.product'][106]['description_sale'] = false;

    syncMenu($this);

    expect(menuItem(101)->description)->toBe('Daging wagyu bagian has luar, dibakar. Pilih saus.')
        ->and(menuItem(104)->description)->toBe('Kentang goreng renyah.')
        ->and(menuItem(106)->description)->toBeNull();
});

it('links each outlet to its restaurant cashier in its POS company', function () {
    syncMenu($this);

    expect($this->solo->fresh())->odoo_pos_config_id->toBe(1)->pos_tax_included->toBeTrue();
    $configRead = collect($this->odoo->calls)->search('search_read pos.config');
    expect($this->odoo->contexts[$configRead]['allowed_company_ids'])->toBe([34]);
});

it('picks the cashier named after the outlet when the company has several', function () {
    $this->odoo->records['pos.config'][7] = ['id' => 7, 'name' => 'POS OBONK SOLO (BACKDATE)', 'company_id' => [34, 'POS OBONK SOLO'],
        'module_pos_restaurant' => true, 'active' => true, 'pricelist_id' => false, 'iface_tax_included' => 'subtotal',
        'limit_categories' => false, 'iface_available_categ_ids' => []];

    syncMenu($this);

    expect($this->solo->fresh()->odoo_pos_config_id)->toBe(1);
});

it('skips an outlet without a restaurant cashier and says so', function () {
    $bali = $this->tenant->run($this->t['tenant']->id, fn () => Outlet::factory()->create([
        'tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali', 'odoo_company_id' => 25, 'odoo_pos_company_id' => 35,
    ]));

    $result = syncMenu($this);

    expect($result['warnings'])->toContain('Obonk Bali: belum ada kasir mode restoran di Odoo.')
        ->and(MenuItem::withoutTenancy()->where('outlet_id', $bali->id)->count())->toBe(0)
        ->and(MenuItem::withoutTenancy()->where('outlet_id', $this->solo->id)->count())->toBe(4);
});

it('copies POS categories and sends drinks to the bar by default', function () {
    syncMenu($this);

    $stations = MenuCategory::withoutTenancy()->orderBy('sequence')->pluck('station', 'name')->all();
    expect($stations)->toBe(['Steak' => 'dapur', 'Snack' => 'dapur', 'Minuman' => 'bar']);
});

it('keeps the station back office chose when syncing again', function () {
    syncMenu($this);
    MenuCategory::withoutTenancy()->where('name', 'Snack')->update(['station' => 'bar', 'station_set_by_user' => true]);
    $this->odoo->records['pos.category'][5]['name'] = 'Snack & Tambahan';

    syncMenu($this);

    expect(MenuCategory::withoutTenancy()->where('odoo_pos_category_id', 5)->sole())
        ->name->toBe('Snack & Tambahan')->station->toBe('bar');
});

it('copies the menu items of the outlet, without packages and items outside any POS category', function () {
    $result = syncMenu($this);

    expect(MenuItem::withoutTenancy()->orderBy('odoo_product_id')->pluck('name')->all())
        ->toBe(['Sirloin Wagyu', 'French Fries', 'Teh Manis Es', 'Kopi Susu'])
        ->and(menuItem(101)->toArray())->toMatchArray([
            'tenant_id' => $this->t['tenant']->id, 'outlet_id' => $this->solo->id, 'odoo_template_id' => 201, 'active' => true,
        ])
        ->and(MenuCategory::withoutTenancy()->find(menuItem(101)->menu_category_id)->name)->toBe('Steak')
        ->and($result['warnings'])->toContain('Obonk Solo: paket "Paket Chicken + Minum" dilewati (paket belum didukung).');
});

it('reads the menu in the outlet\'s POS company', function () {
    syncMenu($this);

    $read = collect($this->odoo->calls)->search('search_read product.product');
    expect($this->odoo->contexts[$read]['allowed_company_ids'])->toBe([34]);
});

it('only copies the categories the cashier is limited to', function () {
    $this->odoo->records['pos.config'][1]['limit_categories'] = true;
    $this->odoo->records['pos.config'][1]['iface_available_categ_ids'] = [4];

    syncMenu($this);

    expect(MenuItem::withoutTenancy()->pluck('name')->all())->toBe(['Sirloin Wagyu']);
});

it('prices each item with the cashier\'s pricelist', function () {
    $result = syncMenu($this);

    expect((float) menuItem(101)->price)->toBe(179000.0)   // fixed price for the product
        ->and((float) menuItem(104)->price)->toBe(27000.0) // 10% off the parent category
        ->and((float) menuItem(106)->price)->toBe(10000.0) // the variant rule; the ended promotion is ignored
        ->and((float) menuItem(107)->price)->toBe(22000.0) // unsupported rule: the sales price
        ->and($result['warnings'])->toContain('Obonk Solo: harga "Kopi Susu" memakai aturan daftar harga yang belum didukung; dipakai harga jual Rp22.000.');
});

it('uses the sales price when the cashier has no pricelist', function () {
    $this->odoo->records['pos.config'][1]['pricelist_id'] = false;

    syncMenu($this);

    expect((float) menuItem(101)->price)->toBe(185000.0);
});

it('shows prices with tax when the cashier shows tax-included prices', function () {
    syncMenu($this);

    expect((float) menuItem(101)->display_price)->toBe(196900.0)
        ->and(menuItem(101)->taxes)->toBe([['id' => 23, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]]);
});

it('shows prices without tax when the cashier shows tax-excluded prices', function () {
    $this->odoo->records['pos.config'][1]['iface_tax_included'] = 'subtotal';

    syncMenu($this);

    expect((float) menuItem(101)->display_price)->toBe(179000.0)
        ->and($this->solo->fresh()->pos_tax_included)->toBeFalse();
});

it('takes a tax already in the price out when showing prices without tax', function () {
    $this->odoo->records['account.tax'][23]['price_include'] = true;
    $this->odoo->records['pos.config'][1]['iface_tax_included'] = 'subtotal';

    syncMenu($this);

    expect((float) menuItem(101)->display_price)->toBe(162727.27);
});

describe('fiscal position of the cashier', function () {
    beforeEach(function () {
        // "Tanpa PB1": Odoo 20 swaps PB1 for a 0% tax (tax_map: original tax id => replacing tax ids).
        $this->odoo->records['pos.config'][1]['default_fiscal_position_id'] = [3, 'Tanpa PB1'];
        $this->odoo->records['account.fiscal.position'] = [3 => ['id' => 3, 'name' => 'Tanpa PB1', 'tax_map' => ['23' => [24]]]];
        $this->odoo->records['account.tax'][24] = ['id' => 24, 'name' => 'PB1 dibebaskan 0%', 'amount' => 0, 'amount_type' => 'percent', 'price_include' => false];
    });

    it('prices the menu with the taxes the cashier puts on the bill', function () {
        syncMenu($this);

        expect((float) menuItem(101)->display_price)->toBe(179000.0)
            ->and(menuItem(101)->taxes)->toBe([['id' => 24, 'name' => 'PB1 dibebaskan 0%', 'amount' => 0, 'included' => false]])
            ->and(menuItem(101)->product_taxes)->toBe([['id' => 23, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]])
            ->and($this->solo->fresh()->odoo_fiscal_position_id)->toBe(3);
    });

    it('drops a tax the fiscal position maps to nothing', function () {
        $this->odoo->records['account.fiscal.position'][3]['tax_map'] = ['23' => []];

        syncMenu($this);

        expect(menuItem(101)->taxes)->toBe([])->and((float) menuItem(101)->display_price)->toBe(179000.0);
    });

    it('goes back to the product taxes once the cashier has no fiscal position', function () {
        syncMenu($this);
        $this->odoo->records['pos.config'][1]['default_fiscal_position_id'] = false;

        syncMenu($this);

        expect(menuItem(101)->taxes)->toBe(menuItem(101)->product_taxes)
            ->and((float) menuItem(101)->display_price)->toBe(196900.0)
            ->and($this->solo->fresh()->odoo_fiscal_position_id)->toBeNull();
    });
});

it('copies the options with their Odoo values and extra price', function () {
    syncMenu($this);

    expect(menuItem(101)->options)->toBe([
        ['attribute_id' => 8, 'name' => 'Kematangan', 'display_type' => 'radio', 'values' => [
            ['id' => 16, 'attribute_value_id' => 116, 'name' => 'Medium Rare', 'price_extra' => 0, 'display_extra' => 0],
            ['id' => 17, 'attribute_value_id' => 117, 'name' => 'Medium', 'price_extra' => 0, 'display_extra' => 0],
            ['id' => 18, 'attribute_value_id' => 118, 'name' => 'Well Done', 'price_extra' => 0, 'display_extra' => 0],
        ]],
        ['attribute_id' => 9, 'name' => 'Saus', 'display_type' => 'radio', 'values' => [
            ['id' => 19, 'attribute_value_id' => 119, 'name' => 'BBQ', 'price_extra' => 0, 'display_extra' => 0],
            ['id' => 20, 'attribute_value_id' => 120, 'name' => 'Mushroom', 'price_extra' => 0, 'display_extra' => 0],
            ['id' => 21, 'attribute_value_id' => 121, 'name' => 'Black Pepper', 'price_extra' => 5000, 'display_extra' => 5500],
        ]],
    ])->and(menuItem(104)->options)->toBe([]);
});

it('copies the shared list of choices with its order', function () {
    $this->odoo->records['product.attribute'][8]['sequence'] = 1;
    $this->odoo->records['product.attribute'][9]['sequence'] = 2;
    $this->odoo->records['product.attribute'][20] = ['id' => 20, 'name' => 'Catatan', 'display_type' => 'multi', 'create_variant' => 'no_variant', 'sequence' => 5];
    // A variant attribute makes separate products, not choices.
    $this->odoo->records['product.attribute'][30] = ['id' => 30, 'name' => 'Warna', 'display_type' => 'color', 'create_variant' => 'always', 'sequence' => 6];
    $this->odoo->records['product.attribute.value'] = [
        40 => ['id' => 40, 'attribute_id' => [8, 'Kematangan'], 'name' => 'Well Done', 'sequence' => 3],
        41 => ['id' => 41, 'attribute_id' => [8, 'Kematangan'], 'name' => 'Medium Rare', 'sequence' => 1],
        42 => ['id' => 42, 'attribute_id' => [20, 'Catatan'], 'name' => 'Saus dipisah', 'sequence' => 1],
        43 => ['id' => 43, 'attribute_id' => [30, 'Warna'], 'name' => 'Merah', 'sequence' => 1],
    ];

    syncMenu($this);

    $groups = OptionGroup::withoutTenancy()->where('active', true)->orderBy('sequence')->get();
    expect($groups->map->only('odoo_attribute_id', 'name', 'multi')->all())->toBe([
        ['odoo_attribute_id' => 8, 'name' => 'Kematangan', 'multi' => false],
        ['odoo_attribute_id' => 9, 'name' => 'Saus', 'multi' => false],
        ['odoo_attribute_id' => 20, 'name' => 'Catatan', 'multi' => true],
    ])->and(OptionValue::withoutTenancy()->where('option_group_id', $groups[0]->id)->orderBy('sequence')->pluck('name')->all())->toBe(['Medium Rare', 'Well Done']);

    // Gone from Odoo: switched off. An empty answer keeps the list.
    unset($this->odoo->records['product.attribute'][20], $this->odoo->records['product.attribute.value'][40]);
    syncMenu($this);
    expect(OptionGroup::withoutTenancy()->where('odoo_attribute_id', 20)->sole()->active)->toBeFalse()
        ->and(OptionValue::withoutTenancy()->where('odoo_value_id', 40)->sole()->active)->toBeFalse();

    $this->odoo->records['product.attribute'] = [];
    syncMenu($this);
    expect(OptionGroup::withoutTenancy()->where('odoo_attribute_id', 8)->sole()->active)->toBeTrue();
});

it('skips an item whose options make variants on the fly', function () {
    $this->odoo->records['product.attribute'][9]['create_variant'] = 'dynamic';

    $result = syncMenu($this);

    expect(MenuItem::withoutTenancy()->where('odoo_product_id', 101)->exists())->toBeFalse()
        ->and($result['warnings'])->toContain('Obonk Solo: "Sirloin Wagyu" dilewati (pilihan varian dinamis belum didukung).');
});

it('copies the cashier\'s tables with a QR code that stays the same', function () {
    syncMenu($this);
    $codes = DiningTable::withoutTenancy()->orderBy('number')->pluck('qr_code', 'number')->all();

    syncMenu($this);

    expect(DiningTable::withoutTenancy()->orderBy('number')->get()->map->only('number', 'floor_name', 'seats', 'odoo_table_id', 'outlet_id')->all())
        ->toBe([
            ['number' => 1, 'floor_name' => 'Lantai 1', 'seats' => 4, 'odoo_table_id' => 11, 'outlet_id' => $this->solo->id],
            ['number' => 2, 'floor_name' => 'Lantai 1', 'seats' => 2, 'odoo_table_id' => 12, 'outlet_id' => $this->solo->id],
            ['number' => 3, 'floor_name' => 'Lantai 1', 'seats' => 6, 'odoo_table_id' => 13, 'outlet_id' => $this->solo->id],
        ])
        ->and(DiningTable::withoutTenancy()->orderBy('number')->pluck('qr_code', 'number')->all())->toBe($codes)
        ->and(collect($codes)->unique())->toHaveCount(3)
        ->and($codes[1])->toMatch('/^[a-z2-9]{12}$/');
});

it('switches off items and tables that are gone from Odoo', function () {
    syncMenu($this);
    unset($this->odoo->records['product.product'][104], $this->odoo->records['restaurant.table'][13]);

    syncMenu($this);

    expect(menuItem(104)->active)->toBeFalse()
        ->and(menuItem(101)->active)->toBeTrue()
        ->and(DiningTable::withoutTenancy()->where('odoo_table_id', 13)->sole()->active)->toBeFalse();
});

it('keeps the menu when Odoo answers with nothing', function () {
    syncMenu($this);
    $this->odoo->records['product.product'] = [];
    $this->odoo->records['restaurant.table'] = [];

    $result = syncMenu($this);

    expect(MenuItem::withoutTenancy()->where('active', true)->count())->toBe(4)
        ->and(DiningTable::withoutTenancy()->where('active', true)->count())->toBe(3)
        ->and($result['warnings'])->toContain('Obonk Solo: Odoo tidak mengirim menu; menu lama dipertahankan.');
});

it('writes nothing for another tenant', function () {
    $other = makeTenant('Resto Lain');

    syncMenu($this);

    expect(MenuItem::withoutTenancy()->where('tenant_id', $other['tenant']->id)->count())->toBe(0)
        ->and(DiningTable::withoutTenancy()->where('tenant_id', $other['tenant']->id)->count())->toBe(0)
        ->and(MenuCategory::withoutTenancy()->where('tenant_id', $other['tenant']->id)->count())->toBe(0);
});
