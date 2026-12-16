<?php

use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\KitchenTicket;
use App\Models\Outlet;
use App\Models\OutletShift;
use App\Models\TableSession;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Queue;

// The outlet's manager (staff role lead) opens the outlet's shift on a staff screen when the outlet opens and closes
// it at the end of the day. Closing warns about what is still open but is always allowed; the warnings stay with the
// shift. The summary counts what happened between opening and closing.

beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00', 'Asia/Jakarta'));
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['qr_ordering' => true, 'odoo_pos_config_id' => 5, 'bills_to_odoo' => false])->save();
    $this->manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    [$this->device, $this->token] = makeDevice($this->t, 'tablet');
    $this->as = function ($staff, string $pin) {
        $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $staff->id, 'pin' => $pin]);

        return $this->withCookie(config('staff.device_cookie'), $this->token);
    };
    $this->manage = fn () => ($this->as)($this->manager, '9090');

    $kitchen = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $bar = makeMenuCategory($this->t, ['name' => 'Minuman', 'station' => 'bar']);
    $coffee = makeMenuCategory($this->t, ['name' => 'Kopi', 'station' => 'barista']);
    $this->steak = makeMenuItem($this->t, ['menu_category_id' => $kitchen->id, 'name' => 'Sirloin', 'price' => 100000, 'display_price' => 110000, 'options' => []]);
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => $bar->id, 'name' => 'Teh', 'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->latte = makeMenuItem($this->t, ['menu_category_id' => $coffee->id, 'name' => 'Latte', 'price' => 30000, 'display_price' => 33000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
});

/** Local time on the test day, as the app keeps it (UTC). */
function shiftAt(string $time): Carbon
{
    return Carbon::parse("2026-12-17 {$time}", 'Asia/Jakarta')->utc();
}

/**
 * An order placed at $placed (local time). $attrs: status, decided, manual_bill; $lines: [item, qty, out, served, cashier].
 */
function shiftOrder($test, DiningTable $table, string $placed, array $lines, array $attrs = []): GuestOrder
{
    // Placed at table 5, then moved where it belongs: an ojol QR takes only dishes with the platform's price.
    $order = makeGuestOrder($test->t, $test->table, array_map(fn ($l) => ['item_id' => $l[0]->id, 'qty' => $l[1]], $lines));
    $order->forceFill([
        'dining_table_id' => $table->id,
        'channel' => $table->channel,
        'status' => $attrs['status'] ?? GuestOrder::CONFIRMED,
        'created_at' => shiftAt($placed),
        'decided_at' => isset($attrs['decided']) ? shiftAt($attrs['decided']) : null,
        'manual_bill' => $attrs['manual_bill'] ?? true,
    ])->save();
    $rows = GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->orderBy('id')->get();
    foreach ($lines as $i => $l) {
        $rows[$i]->forceFill([
            'prepared_at' => isset($l[2]) ? shiftAt($l[2]) : null,
            'served_at' => isset($l[3]) ? shiftAt($l[3]) : null,
            'cashier_qty' => $l[4] ?? null,
        ])->save();
    }

    return $order->fresh();
}

function openShift($test, string $time = '10:00'): OutletShift
{
    Carbon::setTestNow(Carbon::parse("2026-12-17 {$time}", 'Asia/Jakarta'));
    ($test->manage)()->post('/staf/shift/buka');

    return OutletShift::withoutTenancy()->latest('id')->firstOrFail();
}

it('lets the outlet manager open the shift and shows it on the home screen and the service station', function () {
    ($this->manage)()->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('shift', null)->where('canManage', true));

    ($this->manage)()->post('/staf/shift/buka')->assertRedirect('/staf/beranda')->assertSessionHas('notice', 'Shift dibuka 10.00 oleh Budi.');

    $shift = OutletShift::withoutTenancy()->sole();
    expect($shift->outlet_id)->toBe($this->t['outlet']->id)
        ->and($shift->opened_by)->toBe($this->manager->id)
        ->and($shift->opened_at->eq(now()))->toBeTrue()
        ->and($shift->closed_at)->toBeNull()
        ->and($shift->open_outlet_id)->toBe($this->t['outlet']->id);

    // Everyone at the outlet sees it; only the manager may close it.
    ($this->as)($this->waiter, '1357')->get('/staf/beranda')->assertInertia(fn ($page) => $page
        ->where('shift', ['id' => $shift->id, 'since' => '10.00', 'by' => 'Budi'])->where('canManage', false));
    ($this->as)($this->waiter, '1357')->get('/staf/pesanan')->assertInertia(fn ($page) => $page
        ->where('shift', ['id' => $shift->id, 'since' => '10.00', 'by' => 'Budi']));

    // The next day, a shift left open shows its date.
    $this->travel(1)->days();
    ($this->as)($this->waiter, '1357')->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('shift.since', '17/12 10.00'));
});

it('keeps one open shift per outlet', function () {
    openShift($this);
    $this->travel(5)->minutes();

    ($this->manage)()->post('/staf/shift/buka')
        ->assertSessionHasErrors(['shift' => 'Shift sudah dibuka sejak 10.00 oleh Budi. Tutup dulu sebelum membuka shift baru.']);
    expect(OutletShift::withoutTenancy()->count())->toBe(1);

    // Another outlet of the same company opens its own.
    $other = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Buaran']));
    $lead = makeStaff($this->t, '4545', ['name' => 'Joko', 'role' => 'lead', 'outlet_id' => $other->id]);
    [, $token] = makeDevice($this->t, 'tablet', $other);
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $lead->id, 'pin' => '4545']);
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/shift/buka')->assertRedirect('/staf/beranda');
    expect(OutletShift::withoutTenancy()->whereNull('closed_at')->count())->toBe(2);

    // The database refuses a second open shift for the outlet even past the check.
    expect(fn () => app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => OutletShift::create([
        'outlet_id' => $this->t['outlet']->id, 'open_outlet_id' => $this->t['outlet']->id, 'opened_at' => now(), 'opened_by' => $this->manager->id,
    ])))->toThrow(UniqueConstraintViolationException::class);

    // After closing, a new shift opens.
    ($this->manage)()->post('/staf/shift/tutup');
    ($this->manage)()->post('/staf/shift/buka')->assertRedirect('/staf/beranda')->assertSessionHasNoErrors();
    expect(OutletShift::withoutTenancy()->where('outlet_id', $this->t['outlet']->id)->count())->toBe(2);
});

it('lets only the outlet manager open, close and read shifts', function () {
    $waiter = fn () => ($this->as)($this->waiter, '1357');

    $waiter()->get('/staf/shift')->assertForbidden();
    $waiter()->post('/staf/shift/buka')->assertForbidden();
    expect(OutletShift::withoutTenancy()->count())->toBe(0);

    $shift = openShift($this);
    $waiter()->post('/staf/shift/tutup')->assertForbidden();
    $waiter()->get("/staf/shift/{$shift->id}")->assertForbidden();
    expect($shift->fresh()->closed_at)->toBeNull();
});

it('warns about what is still open, closes anyway and keeps the warnings', function () {
    $shift = openShift($this);
    Carbon::setTestNow(Carbon::parse('2026-12-17 21:00', 'Asia/Jakarta'));
    $takeaway = makeDiningTable($this->t, ['takeaway' => true, 'number' => 0]);

    // Not confirmed yet.
    shiftOrder($this, makeDiningTable($this->t, ['number' => 8]), '20:50', [[$this->tea, 1]], ['status' => GuestOrder::WAITING]);
    // Confirmed: steak not out, tea out but not served.
    $open = shiftOrder($this, $this->table, '20:30', [[$this->steak, 2], [$this->tea, 1, '20:40']], ['decided' => '20:32']);
    // Served but not entered at the cashier (a take away order).
    shiftOrder($this, $takeaway, '20:00', [[$this->latte, 1, '20:10', '20:12']], ['decided' => '20:02']);
    // Table 5 is in use.
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => TableSession::create([
        'outlet_id' => $this->t['outlet']->id, 'dining_table_id' => $this->table->id, 'opened_at' => shiftAt('20:32'),
    ]));
    // A ticket the bar printer never printed.
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => KitchenTicket::create([
        'outlet_id' => $this->t['outlet']->id, 'guest_order_id' => $open->id, 'station' => 'bar', 'kind' => 'order', 'payload' => [],
    ]));

    ($this->manage)()->get('/staf/shift')->assertOk()->assertInertia(fn ($page) => $page
        ->component('staf/Shift')
        ->where('shift.id', $shift->id)
        ->where('openItems', [
            ['key' => 'waiting', 'label' => 'Pesanan belum dikonfirmasi', 'count' => 1, 'items' => ['Meja 8 · masuk 20.50']],
            ['key' => 'not_out', 'label' => 'Menu belum keluar dari dapur/bar', 'count' => 2, 'items' => ['Meja 5: 2× Sirloin (Dapur)']],
            ['key' => 'not_served', 'label' => 'Menu sudah keluar, belum diantar', 'count' => 1, 'items' => ['Meja 5: 1× Teh (Bar)']],
            ['key' => 'cashier', 'label' => 'Belum disalin di Rekap kasir', 'count' => 1, 'items' => ['Take Away: 1 porsi belum dimasukkan']],
            ['key' => 'occupied', 'label' => 'Meja masih terisi', 'count' => 1, 'items' => ['Meja 5 · sejak 20.32']],
            ['key' => 'tickets', 'label' => 'Tiket printer belum tercetak', 'count' => 1, 'items' => ['Bar: 1 tiket']],
        ]));

    ($this->manage)()->post('/staf/shift/tutup', ['note' => '  Listrik mati 15 menit  '])
        ->assertRedirect("/staf/shift/{$shift->id}")->assertSessionHas('notice', 'Shift ditutup. Cocokkan ringkasan ini sebelum pulang.');

    $shift->refresh();
    expect($shift->closed_at->eq(now()))->toBeTrue()
        ->and($shift->closed_by)->toBe($this->manager->id)
        ->and($shift->open_outlet_id)->toBeNull()
        ->and($shift->close_note)->toBe('Listrik mati 15 menit')
        ->and(collect($shift->close_warnings)->pluck('key')->all())->toBe(['waiting', 'not_out', 'not_served', 'cashier', 'occupied', 'tickets']);

    // The summary shows what was left, as it was at closing, even after the dishes are finished.
    GuestOrderLine::withoutTenancy()->update(['prepared_at' => now(), 'served_at' => now()]);
    ($this->manage)()->get("/staf/shift/{$shift->id}")->assertOk()->assertInertia(fn ($page) => $page
        ->component('staf/ShiftSummary')
        ->where('report.open', false)
        ->where('report.closed_by', 'Budi')
        ->where('report.note', 'Listrik mati 15 menit')
        ->has('report.warnings', 6)
        ->where('report.unfinished.0.items', ['Meja 5: 2× Sirloin (Dapur)'])
        ->where('report.unfinished.1.items', ['Meja 5: 1× Teh (Bar)']));
    ($this->manage)()->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('shift', null));
});

it('refuses to close when no shift is open', function () {
    ($this->manage)()->post('/staf/shift/tutup')->assertSessionHasErrors(['shift' => 'Belum ada shift yang dibuka di outlet ini.']);
});

it('reports the orders, sales, cancellations and service times of the shift only', function () {
    $shift = openShift($this, '10:00');
    $takeaway = makeDiningTable($this->t, ['takeaway' => true, 'number' => 0]);
    $gofood = makeDiningTable($this->t, ['takeaway' => true, 'channel' => 'gofood', 'number' => 0]);

    // Before the shift opened: not counted.
    shiftOrder($this, $this->table, '09:30', [[$this->steak, 1, '09:40', '09:41', 1]], ['decided' => '09:31']);
    // At a table: 2 steaks entered at the Obonk cashier, 1 latte at the Senyawa cashier.
    shiftOrder($this, $this->table, '12:00', [[$this->steak, 2, '12:20', '12:22', 2], [$this->latte, 1, '12:06', '12:10', 1]], ['decided' => '12:02']);
    // Take away: a tea, entered.
    shiftOrder($this, $takeaway, '13:00', [[$this->tea, 3, '13:05', '13:08', 3]], ['decided' => '13:04']);
    // GoFood: a steak at the platform price as the order keeps it.
    $ojol = shiftOrder($this, $gofood, '14:00', [[$this->steak, 1, '14:30', '14:31', 1]], ['decided' => '14:10']);
    GuestOrderLine::withoutTenancy()->where('guest_order_id', $ojol->id)->update(['display_price' => 125000]);
    // Billed to the Odoo cashier, not by hand: counts what was served.
    shiftOrder($this, $this->table, '15:00', [[$this->tea, 2, '15:05', '15:06'], [$this->steak, 1]], ['decided' => '15:01', 'manual_bill' => false]);
    // Served, not entered at the cashier yet: no sale yet.
    shiftOrder($this, $this->table, '16:00', [[$this->tea, 1, '16:05', '16:06']], ['decided' => '16:01']);
    shiftOrder($this, $this->table, '17:00', [[$this->tea, 1]], ['status' => GuestOrder::REJECTED, 'decided' => '17:03']);
    shiftOrder($this, $this->table, '18:00', [[$this->tea, 1]], ['status' => GuestOrder::CANCELLED]);
    shiftOrder($this, $this->table, '20:55', [[$this->tea, 1]], ['status' => GuestOrder::WAITING]);
    foreach ([['dapur', 1, 110000, '12:30'], ['dapur', 1, 110000, '18:30'], ['kasir', 2, 22000, '19:00'], ['tamu', 1, 11000, '08:00']] as [$stage, $qty, $value, $at]) {
        app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => GuestOrderCancellation::create([
            'outlet_id' => $this->t['outlet']->id, 'guest_order_id' => $ojol->id, 'stage' => $stage, 'name' => 'Sirloin', 'qty' => $qty,
            'value' => $value, 'reason' => 'Uji', 'happened_at' => shiftAt($at),
        ]));
    }

    Carbon::setTestNow(Carbon::parse('2026-12-17 22:00', 'Asia/Jakarta'));
    ($this->manage)()->post('/staf/shift/tutup');
    // Orders after closing are not this shift's.
    shiftOrder($this, $this->table, '22:30', [[$this->tea, 1, '22:35', '22:36', 1]], ['decided' => '22:31']);

    ($this->manage)()->get("/staf/shift/{$shift->id}")->assertInertia(fn ($page) => $page
        ->where('report.opened_at', '17/12/2026 10.00')
        ->where('report.closed_at', '17/12/2026 22.00')
        ->where('report.hours', 12)
        ->where('report.orders', ['placed' => 8, 'confirmed' => 5, 'rejected' => 1, 'cancelled' => 1, 'waiting' => 1])
        ->where('report.sales.total', 220000 + 33000 + 33000 + 125000 + 22000)
        ->where('report.sales.portions', 9)
        ->where('report.sales.counters', [
            ['key' => 'obonk', 'label' => 'Kasir Obonk', 'orders' => 4, 'portions' => 8, 'total' => 400000, 'groups' => [
                ['key' => 'meja', 'label' => 'Meja', 'orders' => 2, 'portions' => 4, 'total' => 242000],
                ['key' => 'takeaway', 'label' => 'Take Away', 'orders' => 1, 'portions' => 3, 'total' => 33000],
                ['key' => 'gofood', 'label' => 'GoFood', 'orders' => 1, 'portions' => 1, 'total' => 125000],
            ]],
            ['key' => 'senyawa', 'label' => 'Kasir Senyawa', 'orders' => 1, 'portions' => 1, 'total' => 33000, 'groups' => [
                ['key' => 'meja', 'label' => 'Meja', 'orders' => 1, 'portions' => 1, 'total' => 33000],
            ]],
        ])
        ->where('report.cancelled', ['qty' => 4, 'value' => 242000, 'stages' => [
            ['stage' => 'dapur', 'label' => 'Dibatalkan dapur/bar', 'qty' => 2, 'value' => 220000],
            ['stage' => 'kasir', 'label' => 'Dibatalkan di kasir (disetujui manager)', 'qty' => 2, 'value' => 22000],
        ]])
        // Decided after 2, 4, 10, 1, 1 and 3 (rejected) minutes.
        ->where('report.times.decide', ['count' => 6, 'median' => 2.5, 'p90' => 10, 'max' => 10])
        // Out after 18, 4, 1, 20, 4, 4 minutes; served after 20, 8, 4, 21, 5, 5.
        ->where('report.times.out.median', 4)
        ->where('report.times.out.max', 20)
        ->where('report.times.served', ['count' => 6, 'median' => 6.5, 'p90' => 21, 'max' => 21])
        ->where('report.unfinished', [
            ['key' => 'not_out', 'label' => 'Menu belum keluar dari dapur/bar', 'count' => 1, 'items' => ['Meja 5: 1× Sirloin (Dapur)']],
        ])
        ->where('report.printer', null));
});

it('notes how the kitchen tickets printed during the shift', function () {
    $this->t['outlet']->forceFill(['kitchen_tickets' => true])->save();
    $shift = openShift($this, '10:00');
    $order = shiftOrder($this, $this->table, '11:00', [[$this->steak, 1]], ['decided' => '11:01']);
    $ticket = fn (string $kind, string $made, ?string $printed) => app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($order, $kind, $made, $printed) {
        $t = KitchenTicket::create(['outlet_id' => $this->t['outlet']->id, 'guest_order_id' => $order->id, 'station' => 'dapur', 'kind' => $kind, 'payload' => []]);
        $t->forceFill(['created_at' => shiftAt($made), 'printed_at' => $printed ? shiftAt($printed) : null])->save();
    });
    $ticket('order', '11:01:00', '11:01:05');
    $ticket('order', '11:30:00', '11:32:00');
    $ticket('reprint', '11:40:00', '11:40:03');
    $ticket('cancel', '12:00:00', null);
    // Before the shift.
    $ticket('order', '09:00:00', null);

    Carbon::setTestNow(Carbon::parse('2026-12-17 13:00', 'Asia/Jakarta'));
    ($this->manage)()->get('/staf/shift')->assertInertia(fn ($page) => $page
        ->where('report.open', true)
        ->where('report.printer', ['tickets' => 4, 'reprints' => 1, 'cancels' => 1, 'unprinted' => 1, 'late' => 1, 'slowest_seconds' => 120]));
});
