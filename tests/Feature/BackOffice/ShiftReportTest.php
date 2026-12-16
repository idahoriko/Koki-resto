<?php

use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\Outlet;
use App\Models\OutletShift;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;

// Back office reads the shifts opened on a day, per outlet or all, each with its report, and downloads them as CSV.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 23:00', 'Asia/Jakarta'));
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    $this->steak = makeMenuItem($this->t, ['menu_category_id' => makeMenuCategory($this->t, ['station' => 'dapur'])->id, 'name' => 'Sirloin',
        'price' => 100000, 'display_price' => 110000, 'options' => []]);
    $this->shift = function (Outlet $outlet, string $opened, ?string $closed, array $attrs = []) {
        return app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => OutletShift::create([
            'outlet_id' => $outlet->id,
            'open_outlet_id' => $closed ? null : $outlet->id,
            'opened_at' => Carbon::parse($opened, 'Asia/Jakarta')->utc(),
            'opened_by' => $this->manager->id,
            'closed_at' => $closed ? Carbon::parse($closed, 'Asia/Jakarta')->utc() : null,
            'closed_by' => $closed ? $this->manager->id : null,
            ...$attrs,
        ]));
    };

    $this->today = ($this->shift)($this->t['outlet'], '2026-12-17 10:00', '2026-12-17 22:00', [
        'close_note' => 'Aman',
        'close_warnings' => [['key' => 'cashier', 'label' => 'Belum disalin di Rekap kasir', 'count' => 1, 'items' => ['Meja 5: 1 porsi belum dimasukkan']]],
    ]);
    ($this->shift)($this->t['outlet'], '2026-12-16 10:00', '2026-12-16 22:00');

    $order = makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 5]), [['item_id' => $this->steak->id, 'qty' => 2]]);
    $order->forceFill(['status' => GuestOrder::CONFIRMED, 'manual_bill' => true, 'created_at' => Carbon::parse('2026-12-17 12:00', 'Asia/Jakarta')->utc(),
        'decided_at' => Carbon::parse('2026-12-17 12:02', 'Asia/Jakarta')->utc()])->save();
    GuestOrderLine::withoutTenancy()->update(['cashier_qty' => 2, 'served_at' => Carbon::parse('2026-12-17 12:30', 'Asia/Jakarta')->utc()]);
});

it('lists the shifts opened on the day with their reports', function () {
    $this->actingAs($this->t['user'])->get('/shift?tanggal=2026-12-17')->assertOk()->assertInertia(fn ($page) => $page
        ->component('shift/Index')
        ->where('date', '2026-12-17')
        ->has('shifts', 1)
        ->where('shifts.0.id', $this->today->id)
        ->where('shifts.0.outlet', 'Obonk Solo')
        ->where('shifts.0.opened_by', 'Budi')
        ->where('shifts.0.note', 'Aman')
        ->where('shifts.0.orders.confirmed', 1)
        ->where('shifts.0.sales.total', 220000)
        ->where('shifts.0.warnings.0.key', 'cashier'));

    $this->actingAs($this->t['user'])->get('/shift?tanggal=2026-12-16')->assertInertia(fn ($page) => $page
        ->has('shifts', 1)->where('shifts.0.sales.total', 0));
});

it('filters by outlet and shows a shift still open', function () {
    $other = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Buaran']));
    ($this->shift)($other, '2026-12-17 11:00', null);

    $this->actingAs($this->t['user'])->get('/shift?tanggal=2026-12-17')->assertInertia(fn ($page) => $page
        ->has('shifts', 2)->where('shifts.0.outlet', 'Obonk Buaran')->where('shifts.0.open', true)->where('shifts.1.outlet', 'Obonk Solo'));
    $this->actingAs($this->t['user'])->get("/shift?tanggal=2026-12-17&outlet={$other->id}")->assertInertia(fn ($page) => $page
        ->where('outlet', $other->id)->has('shifts', 1)->where('shifts.0.closed_at', null));
});

it('downloads the shifts of the day as CSV', function () {
    $csv = $this->actingAs($this->t['user'])->get('/shift/unduh?tanggal=2026-12-17')->assertOk()->streamedContent();

    expect($csv)->toContain('Outlet,Dibuka,"Dibuka oleh",Ditutup')
        ->toContain('"Obonk Solo","17/12/2026 10.00",Budi,"17/12/2026 22.00",Budi,Pesanan,Dikonfirmasi,1,')
        ->toContain('"Penjualan Kasir Obonk",Meja,2,220000')
        ->toContain('"Terbuka saat tutup","Belum disalin di Rekap kasir: Meja 5: 1 porsi belum dimasukkan",1,')
        ->toContain('Catatan,Aman,,')
        ->not->toContain('16/12/2026');
});

it('is for those who decide submissions only', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);
    $this->actingAs($viewer)->get('/shift')->assertForbidden();
    $this->actingAs($viewer)->get('/shift/unduh')->assertForbidden();
});
