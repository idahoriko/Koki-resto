<?php

use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Submission;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Menu, categories, tables, and guest orders belong to one tenant. Back office never sees or changes another tenant's, and a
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

it('cannot open ordering from the QR or move the location of another tenant\'s outlet', function () {
    $this->actingAs($this->a['user'])->patch("/meja/pesan-qr/{$this->b['outlet']->id}", ['on' => true])->assertNotFound();
    $this->actingAs($this->a['user'])->patch("/meja/lokasi/{$this->b['outlet']->id}", ['coordinates' => '-7.5, 110.8', 'radius' => 150])->assertNotFound();

    expect(Outlet::withoutTenancy()->find($this->b['outlet']->id))->qr_ordering->toBeFalse()->latitude->toBeNull();
});

it('keeps a guest order with the tenant of the scanned table', function () {
    $this->b['outlet']->forceFill(['qr_ordering' => true])->save();
    $this->a['outlet']->forceFill(['qr_ordering' => true])->save();
    $itemA = makeMenuItem($this->a, ['name' => 'Menu A', 'options' => []]);
    $ref = (string) Str::uuid();

    // A dish of tenant A ordered through tenant B's table is not on B's menu.
    $this->post("/m/{$this->tableB->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'client_ref' => $ref, 'lines' => [['item_id' => $itemA->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertSessionHasErrors('lines.0');
    $this->post("/m/{$this->tableA->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'client_ref' => $ref, 'lines' => [['item_id' => $itemA->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertRedirect();

    $order = GuestOrder::withoutTenancy()->sole();
    expect($order->tenant_id)->toBe($this->a['tenant']->id)
        ->and(GuestOrderLine::withoutTenancy()->sole()->tenant_id)->toBe($this->a['tenant']->id);

    // Tenant B's table neither shows nor takes over tenant A's order.
    $this->get("/m/{$this->tableB->qr_code}/pesanan/{$ref}")->assertNotFound();
    $this->post("/m/{$this->tableB->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'client_ref' => $ref, 'lines' => [['item_id' => $itemA->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertSessionHasErrors();
    expect(GuestOrder::withoutTenancy()->count())->toBe(1);
});

it('keeps guest orders out of reach without a tenant in context', function () {
    $this->a['outlet']->forceFill(['qr_ordering' => true])->save();
    $item = makeMenuItem($this->a, ['options' => []]);
    $this->post("/m/{$this->tableA->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'client_ref' => (string) Str::uuid(), 'lines' => [['item_id' => $item->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertRedirect();
    app(CurrentTenant::class)->set(null);

    expect(GuestOrder::withoutTenancy()->count())->toBe(1)
        ->and(GuestOrder::count())->toBe(0)
        ->and(GuestOrderLine::count())->toBe(0);
});

it('cannot change another tenant\'s dishes or tables, nor add to its outlet', function () {
    $itemB = MenuItem::withoutTenancy()->where('name', 'Menu B')->sole();
    $this->a['outlet']->forceFill(['odoo_pos_config_id' => 1])->save();
    $categoryA = makeMenuCategory($this->a, ['name' => 'Steak']);
    $menuA = makeMenuItem($this->a, ['menu_category_id' => $categoryA->id, 'name' => 'Menu A', 'options' => []]);
    $as = $this->actingAs($this->a['user']);

    $as->put("/menu/item/{$itemB->id}", ['client_ref' => (string) Str::uuid(), 'name' => 'X', 'menu_category_id' => $categoryA->id, 'price' => 1000])->assertNotFound();
    $as->post("/menu/item/{$itemB->id}/kosong", ['kosong' => true])->assertNotFound();
    $as->post("/menu/item/{$itemB->id}/hapus", ['client_ref' => (string) Str::uuid()])->assertNotFound();
    $as->post("/menu/{$this->b['outlet']->id}/baru", ['client_ref' => (string) Str::uuid(), 'name' => 'Baru', 'menu_category_id' => $categoryA->id, 'price' => 1000])
        ->assertNotFound();
    // Tenant B's category, or tenant B's dish as the one to copy choices from, is not found either.
    $as->post("/menu/{$this->a['outlet']->id}/baru", ['client_ref' => (string) Str::uuid(), 'name' => 'Baru', 'menu_category_id' => $this->categoryB->id, 'price' => 1000])
        ->assertSessionHasErrors('menu_category_id');
    $as->post("/menu/{$this->a['outlet']->id}/baru", ['client_ref' => (string) Str::uuid(), 'name' => 'Baru', 'menu_category_id' => $categoryA->id, 'price' => 1000,
        'like_item_id' => $itemB->id])->assertSessionHasErrors('like_item_id');
    $as->put("/menu/item/{$menuA->id}", ['client_ref' => (string) Str::uuid(), 'name' => 'Menu A', 'menu_category_id' => $this->categoryB->id, 'price' => 1000])
        ->assertSessionHasErrors('menu_category_id');

    $as->post("/meja/{$this->b['outlet']->id}/tambah", ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2])->assertNotFound();
    $as->put("/meja/{$this->tableB->id}", ['client_ref' => (string) Str::uuid(), 'number' => 9, 'seats' => 2])->assertNotFound();
    $as->post("/meja/{$this->tableB->id}/nonaktif", ['client_ref' => (string) Str::uuid()])->assertNotFound();

    expect(Submission::withoutTenancy()->count())->toBe(0)
        ->and(MenuItem::withoutTenancy()->find($itemB->id)->unavailable_at)->toBeNull();
    Queue::assertNothingPushed();
});

it('cannot put photos on another tenant\'s category, nor reach its photos through another tenant', function () {
    Storage::fake('local');
    $photo = fn () => UploadedFile::fake()->image('foto.jpg', 800, 600);

    $this->actingAs($this->a['user'])->post("/menu/kategori/{$this->categoryB->id}/foto", ['photo' => $photo(), 'photo_title' => 'Bukan milik A'])
        ->assertNotFound();
    expect(MenuCategory::withoutTenancy()->find($this->categoryB->id)->photo_path)->toBeNull();

    $this->actingAs($this->b['user'])->post("/menu/kategori/{$this->categoryB->id}/foto", ['photo' => $photo()])->assertRedirect();
    $file = basename(MenuCategory::withoutTenancy()->find($this->categoryB->id)->photo_path);

    $this->get(route('menu.photo', [$this->b['tenant']->id, $file]))->assertOk();
    $this->get(route('menu.photo', [$this->a['tenant']->id, $file]))->assertNotFound();
});

it('shows only the scanned tenant\'s category photos', function () {
    Storage::fake('local');
    makeMenuItem($this->a, ['name' => 'Menu A']);
    $this->actingAs($this->b['user'])->post("/menu/kategori/{$this->categoryB->id}/foto", [
        'photo' => UploadedFile::fake()->image('foto.jpg', 800, 600), 'photo_title' => 'Rahasia B',
    ]);
    auth()->logout();

    $this->get("/m/{$this->tableA->qr_code}")->assertOk()
        ->assertInertia(fn ($page) => $page->has('categories', 1)->where('categories.0.feature', null));
});
