<?php

use App\Models\Outlet;
use App\Tenancy\CurrentTenant;

// A guest scans the QR on a table and sees that outlet's menu (read-only in P1). The code in the QR is the only
// thing that identifies the table; no account, no tenant or outlet from the browser.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['pos_tax_included' => true])->save();
    $this->steak = makeMenuCategory($this->t, ['name' => 'Steak', 'sequence' => 1]);
    $this->drinks = makeMenuCategory($this->t, ['name' => 'Minuman', 'sequence' => 3, 'station' => 'bar']);
    makeMenuItem($this->t, ['menu_category_id' => $this->steak->id, 'name' => 'Sirloin Wagyu', 'description' => 'Daging wagyu bagian has luar.']);
    makeMenuItem($this->t, ['menu_category_id' => $this->drinks->id, 'name' => 'Teh Manis Es', 'price' => 10000, 'display_price' => 11000, 'options' => []]);
    makeMenuItem($this->t, ['menu_category_id' => $this->steak->id, 'name' => 'Menu lama', 'active' => false]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
});

it('shows the menu of the table\'s outlet without signing in', function () {
    $this->get("/m/{$this->table->qr_code}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('pesan/Menu')
            ->where('outlet', ['name' => 'Obonk Solo', 'brand' => 'Obonk', 'theme' => 'obonk', 'tax_included' => true])
            ->where('table', 'Meja 5')
            ->where('code', $this->table->qr_code)
            ->where('ordering', false)
            ->has('categories', 2)
            ->where('categories.0.name', 'Steak')
            ->has('categories.0.items', 1)
            ->where('categories.0.items.0.name', 'Sirloin Wagyu')
            ->where('categories.0.items.0.description', 'Daging wagyu bagian has luar.')
            ->where('categories.0.items.0.price', 196900)
            ->where('categories.0.items.0.options.1.values.2', ['id' => 21, 'name' => 'Black Pepper', 'extra' => 5500])
            ->where('categories.1.items.0.name', 'Teh Manis Es')
            ->missing('categories.0.items.0.odoo_product_id')
            ->missing('categories.0.station'));
});

it('uses the KOKI look for brands without their own', function () {
    $this->t['outlet']->update(['brand' => 'Bebek H. Slamet']);

    $this->get("/m/{$this->table->qr_code}")->assertInertia(fn ($page) => $page->where('outlet.theme', 'koki'));
});

it('does not show the menu of another outlet of the same tenant', function () {
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id]));
    makeMenuItem(['tenant' => $this->t['tenant'], 'outlet' => $bali], ['menu_category_id' => $this->steak->id, 'name' => 'Iga Bali']);

    $this->get("/m/{$this->table->qr_code}")->assertOk()
        ->assertInertia(fn ($page) => $page->has('categories.0.items', 1)->where('categories.0.items.0.name', 'Sirloin Wagyu'));
});

it('shows a friendly page for an unknown code', function () {
    $this->get('/m/abcdefghjkmn')->assertNotFound()
        ->assertInertia(fn ($page) => $page->component('pesan/TidakDitemukan')->missing('outlet'));
});

it('shows a friendly page for a table that is no longer in use', function () {
    $this->table->forceFill(['active' => false])->save();

    $this->get("/m/{$this->table->qr_code}")->assertNotFound()
        ->assertInertia(fn ($page) => $page->component('pesan/TidakDitemukan'));
});

it('slows down someone guessing codes', function () {
    foreach (range(1, 60) as $i) {
        $this->get('/m/abcdefghjkm'.chr(97 + $i % 20));
    }

    $this->get("/m/{$this->table->qr_code}")->assertStatus(429);
});
