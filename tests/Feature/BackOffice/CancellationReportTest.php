<?php

use App\Models\GuestOrderCancellation;
use App\Models\Outlet;
use App\Models\User;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;

// The back office report of cancelled guest orders and dishes, per outlet and day (local time), for managers and
// finance, with a CSV download; plus confirmed dishes that never came out.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-05 19:30', 'Asia/Jakarta'));
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    $this->cook = makeStaff($this->t, '2468', ['name' => 'Dewi', 'role' => 'kitchen']);
    $this->sirloin = makeMenuItem($this->t);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $record = fn (array $attrs) => app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => GuestOrderCancellation::create([
        'outlet_id' => $this->t['outlet']->id, 'guest_order_id' => $this->order->id, 'name' => 'Sirloin Wagyu', 'qty' => 1, 'value' => 196900,
        'happened_at' => now(), ...$attrs,
    ]));
    $this->order = makeGuestOrder($this->t, $this->table, [['item_id' => $this->sirloin->id, 'qty' => 3, 'option_ids' => [17, 20]]]);
    $record(['stage' => 'dapur', 'reason' => 'Bahan habis', 'cancelled_by' => $this->cook->id, 'happened_at' => now()->subHour()]);
    $record(['stage' => 'kasir', 'reason' => 'Tamu batal', 'cancelled_by' => $this->waiter->id, 'approved_by' => $this->cook->id]);
    $record(['stage' => 'kasir_odoo', 'reason' => 'Dihapus langsung di kasir (tanpa persetujuan)', 'qty' => 2, 'value' => 393800]);
    // Yesterday: not on today's report.
    $record(['stage' => 'tamu', 'reason' => 'Dibatalkan tamu', 'happened_at' => now()->subDay()]);
});

it('shows today\'s cancellations by stage with value, reason, who, and who approved', function () {
    $this->actingAs($this->t['user'])->get('/pembatalan')->assertOk()
        ->assertInertia(fn ($page) => $page->component('pembatalan/Index')
            ->where('date', '2026-12-05')
            ->where('total', 787600)
            ->where('stages.2', ['stage' => 'dapur', 'label' => 'Dibatalkan dapur/bar', 'qty' => 1, 'value' => 196900])
            ->where('stages.4', ['stage' => 'kasir_odoo', 'label' => 'Dihapus langsung di kasir Odoo', 'qty' => 2, 'value' => 393800])
            ->has('rows', 3)
            ->where('rows.0', ['id' => GuestOrderCancellation::withoutTenancy()->where('stage', 'dapur')->value('id'), 'time' => '18.30',
                'outlet' => 'Obonk Solo', 'table' => 'Meja 5', 'name' => 'Sirloin Wagyu', 'qty' => 1, 'value' => 196900, 'stage' => 'dapur',
                'stage_label' => 'Dibatalkan dapur/bar', 'reason' => 'Bahan habis', 'by' => 'Dewi', 'approved_by' => null])
            ->where('rows.1.approved_by', 'Dewi'));
});

it('shows another day and one outlet', function () {
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali']));

    $this->actingAs($this->t['user'])->get('/pembatalan?tanggal=2026-12-04')
        ->assertInertia(fn ($page) => $page->has('rows', 1)->where('rows.0.by', 'Tamu'));
    $this->actingAs($this->t['user'])->get("/pembatalan?outlet={$bali->id}")
        ->assertInertia(fn ($page) => $page->where('outlet', $bali->id)->has('rows', 0));
});

it('lists confirmed dishes that never came out after an hour', function () {
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($this->order, $this->waiter, []));
    $this->actingAs($this->t['user'])->get('/pembatalan')->assertInertia(fn ($page) => $page->has('notOut', 0));

    $this->travel(61)->minutes();
    $this->actingAs($this->t['user'])->get('/pembatalan')
        ->assertInertia(fn ($page) => $page->has('notOut', 1)->where('notOut.0.name', 'Sirloin Wagyu')->where('notOut.0.qty', 3)->where('notOut.0.minutes', 61));
});

it('downloads the day as CSV for finance', function () {
    $csv = $this->actingAs($this->t['user'])->get('/pembatalan/unduh')->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=pembatalan-2026-12-05.csv')->streamedContent();

    $lines = array_map('str_getcsv', array_filter(explode("\n", $csv)));
    expect($lines[0])->toBe(['Tanggal', 'Jam', 'Outlet', 'Meja', 'Menu', 'Porsi', 'Nilai', 'Tahap', 'Alasan', 'Dibatalkan oleh', 'Disetujui oleh'])
        ->and($lines)->toHaveCount(4)
        ->and($lines[2])->toBe(['2026-12-05', '19:30', 'Obonk Solo', 'Meja 5', 'Sirloin Wagyu', '1', '196900', 'Dibatalkan di kasir (disetujui manager)', 'Tamu batal', 'Rina', 'Dewi']);
});

it('shows today\'s kitchen and cashier cancellations on the outlet card', function () {
    $this->actingAs($this->t['user'])->get('/dashboard')
        ->assertInertia(fn ($page) => $page->where('outlets.0.cancelled', ['qty' => 4, 'value' => 787600, 'unapproved' => 1])->where('outlets.0.alert', true));
});

it('is for back office only', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->get('/pembatalan')->assertForbidden();
    $this->actingAs($viewer)->get('/pembatalan/unduh')->assertForbidden();
});

it('asks guests to sign in', function () {
    $this->get('/pembatalan')->assertRedirect('/login');
});
