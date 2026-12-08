<?php

use App\Jobs\SyncMenuForTenant;
use App\Models\DiningTable;
use App\Models\MenuCategory;
use App\Models\Outlet;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;

// Back office pages for the restaurant POS: Menu (categories routed to the kitchen or the bar, the synced menu) and
// Meja & QR (the outlet's tables, a printable QR sheet, and a new code when a sticker must stop working).

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->steak = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $this->drinks = makeMenuCategory($this->t, ['name' => 'Minuman', 'station' => 'dapur', 'sequence' => 3]);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $this->steak->id, 'name' => 'Sirloin Wagyu']);
    makeMenuItem($this->t, ['menu_category_id' => $this->drinks->id, 'name' => 'Teh Manis Es', 'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
});

it('shows the outlet\'s menu grouped by category with its station', function () {
    $this->actingAs($this->t['user'])->get('/menu')->assertOk()
        ->assertInertia(fn ($page) => $page->component('menu/Index')
            ->where('outlet.name', 'Obonk Solo')
            ->has('categories', 2)
            ->where('categories.0.name', 'Steak')
            ->where('categories.0.station', 'dapur')
            ->where('categories.0.items.0.name', 'Sirloin Wagyu')
            ->where('categories.0.items.0.display_price', 196900)
            ->where('categories.0.items.0.options.1.name', 'Saus')
            ->where('categories.1.items.0.name', 'Teh Manis Es')
            ->where('canManage', true));
});

it('switches between outlets of the tenant', function () {
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali']));

    $this->actingAs($this->t['user'])->get("/menu?outlet={$bali->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('outlet.name', 'Obonk Bali')->has('outlets', 2)->has('categories', 2)
            ->where('categories.0.items', []));
});

it('sends a category to the bar and remembers it was chosen by hand', function () {
    $this->actingAs($this->t['user'])->patch("/menu/kategori/{$this->drinks->id}", ['station' => 'bar'])
        ->assertRedirect()->assertSessionHas('notice', 'Minuman sekarang tampil di layar bar.');

    expect(MenuCategory::withoutTenancy()->find($this->drinks->id))->station->toBe('bar')->station_set_by_user->toBeTrue();
});

it('sends a Senyawa category to the barista or pastry screen', function () {
    $this->actingAs($this->t['user'])->patch("/menu/kategori/{$this->drinks->id}", ['station' => 'barista'])
        ->assertSessionHas('notice', 'Minuman sekarang tampil di layar barista.');
    $this->actingAs($this->t['user'])->patch("/menu/kategori/{$this->steak->id}", ['station' => 'pastry'])
        ->assertSessionHas('notice', 'Steak sekarang tampil di layar pastry.');

    expect(MenuCategory::withoutTenancy()->find($this->drinks->id)->station)->toBe('barista')
        ->and(MenuCategory::withoutTenancy()->find($this->steak->id)->station)->toBe('pastry');
});

it('only accepts the kitchen or the bar', function () {
    $this->actingAs($this->t['user'])->patch("/menu/kategori/{$this->drinks->id}", ['station' => 'kasir'])
        ->assertSessionHasErrors('station');

    expect(MenuCategory::withoutTenancy()->find($this->drinks->id)->station)->toBe('dapur');
});

it('queues a menu sync for the tenant', function () {
    $this->actingAs($this->t['user'])->post('/menu/sinkron')->assertRedirect()
        ->assertSessionHas('notice', 'Sinkron menu dan meja dari Odoo sedang berjalan. Muat ulang halaman sebentar lagi.');

    Queue::assertPushed(SyncMenuForTenant::class, fn ($job) => $job->tenantId === $this->t['tenant']->id);
});

it('lists the outlet\'s tables with the link their QR opens', function () {
    makeDiningTable($this->t, ['number' => 2, 'active' => false]);

    $this->actingAs($this->t['user'])->get('/meja')->assertOk()
        ->assertInertia(fn ($page) => $page->component('meja/Index')
            ->has('tables', 2)
            ->where('tables.0.number', 2)
            ->where('tables.0.active', false)
            ->where('tables.1.number', 5)
            ->where('tables.1.qr_url', url("/m/{$this->table->qr_code}")));
});

it('prints a QR card for every active table of the outlet', function () {
    makeDiningTable($this->t, ['number' => 2, 'active' => false]);

    $this->actingAs($this->t['user'])->get('/meja/cetak')->assertOk()
        ->assertInertia(fn ($page) => $page->component('meja/Cetak')
            ->where('outlet.name', 'Obonk Solo')
            ->has('tables', 1)
            ->where('tables.0.label', 'Meja 5')
            ->where('tables.0.qr_url', url("/m/{$this->table->qr_code}")));
});

it('gives a table a new QR code so the old sticker stops working', function () {
    $old = $this->table->qr_code;

    $this->actingAs($this->t['user'])->post("/meja/{$this->table->id}/ganti-kode")->assertRedirect()
        ->assertSessionHas('notice', 'Kode QR Meja 5 diganti. Cetak dan tempel stiker baru; stiker lama tidak berlaku lagi.');

    expect(DiningTable::withoutTenancy()->find($this->table->id)->qr_code)->not->toBe($old)->toMatch('/^[a-z2-9]{12}$/');
    $this->get("/m/{$old}")->assertNotFound();
});

it('opens and closes ordering from the QR for an outlet', function () {
    $this->actingAs($this->t['user'])->get('/meja')->assertInertia(fn ($page) => $page->where('outlet.qr_ordering', false));

    $this->actingAs($this->t['user'])->patch("/meja/pesan-qr/{$this->t['outlet']->id}", ['on' => true])
        ->assertSessionHas('notice', 'Pelanggan di Obonk Solo sekarang bisa memesan dari QR meja.');
    expect(Outlet::withoutTenancy()->find($this->t['outlet']->id)->qr_ordering)->toBeTrue();
    $this->actingAs($this->t['user'])->get('/meja')->assertInertia(fn ($page) => $page->where('outlet.qr_ordering', true));

    $this->actingAs($this->t['user'])->patch("/meja/pesan-qr/{$this->t['outlet']->id}", ['on' => false])
        ->assertSessionHas('notice', 'Pesanan dari QR di Obonk Solo ditutup. QR meja hanya menampilkan menu.');
    expect(Outlet::withoutTenancy()->find($this->t['outlet']->id)->qr_ordering)->toBeFalse();
});

it('sets the outlet\'s location for orders from the QR', function () {
    $this->actingAs($this->t['user'])->patch("/meja/lokasi/{$this->t['outlet']->id}", ['coordinates' => ' -7.56772,110.81153 ', 'radius' => 200])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', 'Lokasi Obonk Solo disimpan. Pesanan dari QR hanya diterima dari HP dalam radius 200 m.');
    $outlet = Outlet::withoutTenancy()->find($this->t['outlet']->id);
    expect((float) $outlet->latitude)->toBe(-7.56772)->and((float) $outlet->longitude)->toBe(110.81153)->and($outlet->order_radius_m)->toBe(200);

    $this->actingAs($this->t['user'])->get('/meja')->assertInertia(fn ($page) => $page
        ->where('outlet.coordinates', '-7.56772, 110.81153')->where('outlet.order_radius_m', 200));

    $this->actingAs($this->t['user'])->patch("/meja/lokasi/{$this->t['outlet']->id}", ['coordinates' => '', 'radius' => null])
        ->assertSessionHas('notice', 'Lokasi Obonk Solo dihapus. Pesanan dari QR tidak dicek lokasinya.');
    expect(Outlet::withoutTenancy()->find($this->t['outlet']->id)->latitude)->toBeNull();
});

it('only accepts coordinates as Google Maps shows them and a sensible radius', function (array $input) {
    $this->actingAs($this->t['user'])->patch("/meja/lokasi/{$this->t['outlet']->id}", $input)->assertSessionHasErrors();

    expect(Outlet::withoutTenancy()->find($this->t['outlet']->id)->latitude)->toBeNull();
})->with([
    'words' => [['coordinates' => 'Jl. Supomo 11', 'radius' => 150]],
    'one number' => [['coordinates' => '-7.56772', 'radius' => 150]],
    'off the earth' => [['coordinates' => '-97.1, 110.8', 'radius' => 150]],
    'tiny radius' => [['coordinates' => '-7.56772, 110.81153', 'radius' => 10]],
    'huge radius' => [['coordinates' => '-7.56772, 110.81153', 'radius' => 5000]],
]);

it('lets other roles see the menu but not change it', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->get('/menu')->assertOk()->assertInertia(fn ($page) => $page->where('canManage', false));
    $this->actingAs($viewer)->patch("/menu/kategori/{$this->drinks->id}", ['station' => 'bar'])->assertForbidden();
    $this->actingAs($viewer)->post('/menu/sinkron')->assertForbidden();
    $this->actingAs($viewer)->get('/meja/cetak')->assertForbidden();
    $this->actingAs($viewer)->post("/meja/{$this->table->id}/ganti-kode")->assertForbidden();
    $this->actingAs($viewer)->patch("/meja/pesan-qr/{$this->t['outlet']->id}", ['on' => true])->assertForbidden();
    $this->actingAs($viewer)->patch("/meja/lokasi/{$this->t['outlet']->id}", ['coordinates' => '-7.5, 110.8', 'radius' => 150])->assertForbidden();

    expect(MenuCategory::withoutTenancy()->find($this->drinks->id)->station)->toBe('dapur');
    expect(DiningTable::withoutTenancy()->find($this->table->id)->qr_code)->toBe($this->table->qr_code);
    expect(Outlet::withoutTenancy()->find($this->t['outlet']->id)->qr_ordering)->toBeFalse();
    Queue::assertNothingPushed();
});

it('asks guests to sign in', function () {
    $this->get('/menu')->assertRedirect('/login');
    $this->get('/meja')->assertRedirect('/login');
});

it('opens on an outlet that has a restaurant cashier', function () {
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Bebek Buaran']));
    $this->t['outlet']->forceFill(['odoo_pos_config_id' => 1])->save();

    $this->actingAs($this->t['user'])->get('/menu')->assertOk()->assertInertia(fn ($page) => $page->where('outlet.name', 'Obonk Solo'));
    $this->actingAs($this->t['user'])->get('/meja')->assertOk()->assertInertia(fn ($page) => $page->where('outlet.name', 'Obonk Solo'));
});
