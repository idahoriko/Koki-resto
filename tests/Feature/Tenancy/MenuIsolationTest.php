<?php

use App\Models\DiningTable;
use App\Models\MenuCategory;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

// Menu, categories, and tables belong to one tenant. Back office never sees or changes another tenant's, and a
// table's QR code only ever opens its own tenant's outlet.

beforeEach(function () {
    Queue::fake();
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->b['outlet']->update(['name' => 'Outlet B']);
    $this->categoryB = makeMenuCategory($this->b, ['name' => 'Rahasia B', 'station' => 'dapur']);
    makeMenuItem($this->b, ['menu_category_id' => $this->categoryB->id, 'name' => 'Menu B']);
    $this->tableB = makeDiningTable($this->b, ['number' => 9]);
    $this->tableA = makeDiningTable($this->a, ['number' => 1]);
});

it('does not list another tenant\'s categories, menu, or tables', function () {
    $this->actingAs($this->a['user'])->get('/menu')->assertOk()
        ->assertInertia(fn ($page) => $page->has('categories', 0)->has('outlets', 1)->where('outlet.name', $this->a['outlet']->name));
    $this->actingAs($this->a['user'])->get('/meja')->assertOk()
        ->assertInertia(fn ($page) => $page->has('tables', 1)->where('tables.0.number', 1));
    $this->actingAs($this->a['user'])->get('/meja/cetak')->assertOk()
        ->assertInertia(fn ($page) => $page->has('tables', 1));
});

it('ignores another tenant\'s outlet in the address', function () {
    $this->actingAs($this->a['user'])->get("/menu?outlet={$this->b['outlet']->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('outlet.name', $this->a['outlet']->name));
    $this->actingAs($this->a['user'])->get("/meja/cetak?outlet={$this->b['outlet']->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('outlet.name', $this->a['outlet']->name)->has('tables', 1));
});

it('cannot change another tenant\'s category or table', function () {
    $this->actingAs($this->a['user'])->patch("/menu/kategori/{$this->categoryB->id}", ['station' => 'bar'])->assertNotFound();
    $this->actingAs($this->a['user'])->post("/meja/{$this->tableB->id}/ganti-kode")->assertNotFound();

    expect(MenuCategory::withoutTenancy()->find($this->categoryB->id)->station)->toBe('dapur')
        ->and(DiningTable::withoutTenancy()->find($this->tableB->id)->qr_code)->toBe($this->tableB->qr_code);
});

it('opens only the tenant of the scanned table', function () {
    makeMenuItem($this->a, ['name' => 'Menu A']);

    $this->get("/m/{$this->tableA->qr_code}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('outlet.name', $this->a['outlet']->name)
            ->has('categories', 1)->where('categories.0.items.0.name', 'Menu A'));
    $this->get("/m/{$this->tableB->qr_code}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('outlet.name', 'Outlet B')
            ->has('categories', 1)->where('categories.0.items.0.name', 'Menu B'));
});

it('shows nothing to a user without a tenant', function () {
    $this->actingAs(User::factory()->create())->get('/menu')->assertOk()
        ->assertInertia(fn ($page) => $page->where('outlet', null)->has('categories', 0));
});
