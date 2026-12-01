<?php

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Database\Seeders\Data\ObonkMenu;
use Database\Seeders\DatabaseSeeder;

// database/data/menu-obonk-solo-2025.json is the Obonk Solo e-menu 2025 (Obonk and Senyawa): the local seeder and
// the draft cashier menu on Odoo 20 staging (deploy/odoo-staging/menu-solo.py) both read it.

it('keeps the e-menu file whole: known options, prices before PB1, one name per dish', function () {
    $data = ObonkMenu::data();
    $names = [];
    foreach ($data['categories'] as $category) {
        expect($category['station'])->toBeIn(MenuCategory::STATIONS)
            ->and($category['brand'])->toBeIn(['Obonk', 'Senyawa']);
        foreach ($category['items'] as $item) {
            $names[] = $item['name'];
            expect($item['price'])->toBeInt()->toBeGreaterThan(0)->and($item['price'] % 1000)->toBe(0);
            foreach ($item['options'] ?? [] as $option) {
                if (is_string($option)) {
                    expect($data['options'])->toHaveKey($option);
                } else {
                    expect($option)->toHaveKeys(['name', 'values']);
                }
            }
        }
    }

    expect($names)->toHaveCount(97)->and(array_unique($names))->toHaveCount(97);
});

it('sends each category to the station Odoo menu sync would pick from its name', function () {
    foreach (ObonkMenu::categories() as $category) {
        expect(MenuCategory::defaultStation($category['name']))->toBe($category['station'], $category['name']);
    }
});

it('seeds the e-menu with printed prices, before PB1, like the draft cashier', function () {
    $this->seed(DatabaseSeeder::class);

    $tenant = Tenant::where('slug', 'pt-koki')->sole();
    app(CurrentTenant::class)->run($tenant->id, function () {
        $solo = Outlet::where('name', 'Obonk Solo')->sole();
        $sirloin = MenuItem::where('outlet_id', $solo->id)->where('name', 'Sirloin Meltique')->sole();

        expect($solo->pos_tax_included)->toBeFalse()
            ->and(MenuItem::where('outlet_id', $solo->id)->where('active', true)->count())->toBe(97)
            ->and((float) $sirloin->price)->toBe(91000.0)
            ->and((float) $sirloin->display_price)->toBe(91000.0)
            ->and(array_column($sirloin->options, 'name'))->toBe(['Ukuran', 'Kematangan', 'Saus'])
            ->and($sirloin->options[0]['values'][1])->toMatchArray(['name' => 'Reguler', 'price_extra' => 23000, 'display_extra' => 23000])
            ->and(MenuCategory::where('name', 'Mocktail')->sole()->station)->toBe('bar');
    });
});
