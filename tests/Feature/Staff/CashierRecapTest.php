<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\Outlet;
use App\Models\Submission;
use App\Models\User;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;

// Until Obonk Solo's cashier moves to Odoo 20 (1 Jan 2027), the cashier copies QR orders into the old Odoo 12 POS by
// hand. Back office switches "Kirim tagihan ke kasir" off for the outlet: confirmed orders then wait on the cashier's
// recap per table, once their dishes are served (Siap saji), instead of going to the Odoo bill, and leave it once the
// cashier marks them entered. Portions
// cancelled after that come back as "remove at the cashier" until the cashier marks them removed.

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['pos_tax_included' => false, 'qr_ordering' => true, 'odoo_pos_config_id' => 5, 'bills_to_odoo' => false])->save();
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    $this->cashier = makeStaff($this->t, '8080', ['name' => 'Sari', 'role' => 'service']);
    $this->cook = makeStaff($this->t, '2468', ['name' => 'Dewi', 'role' => 'kitchen']);
    $this->manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    $steaks = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $steaks->id]);
    $this->fries = makeMenuItem($this->t, ['menu_category_id' => $steaks->id, 'name' => 'French Fries',
        'price' => 20000, 'display_price' => 22000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $this->order = recapOrder($this, $this->table, [
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 21], 'note' => 'saus dipisah'],
        ['item_id' => $this->fries->id, 'qty' => 1],
    ]);

    [, $this->token] = makeDevice($this->t, 'cashier');
});

/** A guest order the service station confirmed, its dishes out of the kitchen and served unless asked otherwise. */
function recapOrder($test, $table, array $lines, bool $served = true): GuestOrder
{
    $order = makeGuestOrder($test->t, $table, $lines);
    app(CurrentTenant::class)->run($test->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($order, $test->waiter, []));
    if ($served) {
        GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->update(['prepared_at' => now(), 'served_at' => now()]);
    }

    return $order->fresh();
}

/** The cashier's device, signed in again (another device signing in replaces the test's staff session). */
function atCashier($test)
{
    $test->withCookie(config('staff.device_cookie'), $test->token)->post('/staf/masuk', ['staff_member_id' => $test->cashier->id, 'pin' => '8080']);

    return $test->withCookie(config('staff.device_cookie'), $test->token);
}

function recapLine(string $name): GuestOrderLine
{
    return GuestOrderLine::withoutTenancy()->where('name', $name)->latest('id')->firstOrFail();
}

/** The cashier tells the app how many portions of each line are now on the Odoo 12 bill. */
function markEntered($test, array $qtyByName)
{
    return atCashier($test)->post('/staf/kasir/catat', ['lines' => collect($qtyByName)
        ->map(fn ($qty, $name) => ['id' => recapLine($name)->id, 'qty' => $qty])->values()->all()]);
}

/** Out of the kitchen, then served by a waiter (Siap saji). */
function kitchenOut($test, array $names): void
{
    [, $kitchen] = makeDevice($test->t, 'kitchen');
    $ids = array_map(fn ($n) => recapLine($n)->id, $names);
    $test->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/masuk', ['staff_member_id' => $test->cook->id, 'pin' => '2468']);
    $test->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/layar/dapur/keluar', ['line_ids' => $ids]);
    $test->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/siap-saji/antar', ['line_ids' => $ids]);
}

it('lets back office stop sending table bills to the Odoo cashier for an outlet', function () {
    $outlet = $this->t['outlet'];
    $outlet->forceFill(['bills_to_odoo' => true])->save();

    $this->actingAs($this->t['user'])->patch("/meja/tagihan/{$outlet->id}", ['on' => false])
        ->assertSessionHas('notice', 'Tagihan meja Obonk Solo tidak dikirim ke kasir Odoo. Kasir menyalin pesanan dari Rekap kasir.');
    expect(Outlet::withoutTenancy()->find($outlet->id)->bills_to_odoo)->toBeFalse();
    $this->actingAs($this->t['user'])->get('/meja')->assertInertia(fn ($page) => $page->where('outlet.bills_to_odoo', false));

    $this->actingAs($this->t['user'])->patch("/meja/tagihan/{$outlet->id}", ['on' => true])
        ->assertSessionHas('notice', 'Menu yang diantar ke meja di Obonk Solo sekarang masuk tagihan kasir Odoo.');
    expect(Outlet::withoutTenancy()->find($outlet->id)->bills_to_odoo)->toBeTrue();

    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);
    $this->actingAs($viewer)->patch("/meja/tagihan/{$outlet->id}", ['on' => false])->assertForbidden();
    expect(Outlet::withoutTenancy()->find($outlet->id)->bills_to_odoo)->toBeTrue();
});

it('opens the cashier screen on the recap after the PIN', function () {
    [, $device] = makeDevice($this->t, 'cashier');
    $this->withCookie(config('staff.device_cookie'), $device)->post('/staf/masuk', ['staff_member_id' => $this->cashier->id, 'pin' => '8080'])
        ->assertRedirect('/staf/kasir');
});

it('lists served dishes per table for the cashier to copy, with options, note, and price', function () {
    $this->travel(5)->minutes();
    $other = recapOrder($this, makeDiningTable($this->t, ['number' => 7]), [['item_id' => $this->fries->id, 'qty' => 2]]);
    // A second order at table 5 joins the same table on the recap, as on the cashier's table bill.
    $this->travel(2)->minutes();
    recapOrder($this, $this->table, [['item_id' => $this->fries->id, 'qty' => 1]]);
    // Orders still waiting for the service station are not on the recap.
    makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 8]), [['item_id' => $this->fries->id, 'qty' => 1]]);

    atCashier($this)->get('/staf/kasir')->assertOk()->assertInertia(fn ($page) => $page
        ->component('staf/Kasir')
        ->where('manual', true)
        ->where('counters', [['key' => 'obonk', 'label' => 'Kasir Obonk']])
        ->has('tables', 2)
        ->where('tables.0.table', 'Meja 5')
        ->has('tables.0.lines', 3)
        ->where('tables.0.lines.0', fn ($l) => $l['name'] === 'Sirloin Wagyu' && $l['enter'] === 2 && $l['remove'] === 0 && $l['counter'] === 'obonk'
            && $l['options'] === ['Medium', 'Black Pepper'] && $l['note'] === 'saus dipisah' && $l['unit'] == 202400 && is_string($l['served']))
        ->where('tables.0.lines.2.enter', 1)
        ->where('tables.1.table', 'Meja 7')
        ->where('tables.1.lines.0.id', GuestOrderLine::withoutTenancy()->where('guest_order_id', $other->id)->value('id')));
});

it('splits the recap between the Obonk cashier and the Senyawa cashier, by station', function () {
    // Senyawa's drinks and food go to the barista and pastry screens, and Senyawa still has its own Odoo 12 cashier.
    $coffee = makeMenuCategory($this->t, ['name' => 'Espresso Base', 'station' => 'barista']);
    $cakes = makeMenuCategory($this->t, ['name' => 'Dessert', 'station' => 'pastry']);
    $latte = makeMenuItem($this->t, ['menu_category_id' => $coffee->id, 'name' => 'Caffe Latte', 'price' => 30000, 'display_price' => 33000, 'options' => []]);
    $cake = makeMenuItem($this->t, ['menu_category_id' => $cakes->id, 'name' => 'Brownies', 'price' => 25000, 'display_price' => 27500, 'options' => []]);
    $this->travel(1)->minutes();
    recapOrder($this, $this->table, [['item_id' => $latte->id, 'qty' => 2], ['item_id' => $cake->id, 'qty' => 1]]);

    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page
        ->where('counters', [['key' => 'obonk', 'label' => 'Kasir Obonk'], ['key' => 'senyawa', 'label' => 'Kasir Senyawa']])
        ->has('tables', 1)
        ->where('tables.0.lines', fn ($lines) => collect($lines)->mapWithKeys(fn ($l) => [$l['name'] => $l['counter']])->all()
            === ['Sirloin Wagyu' => 'obonk', 'French Fries' => 'obonk', 'Caffe Latte' => 'senyawa', 'Brownies' => 'senyawa']));

    // Each cashier marks their own dishes; the day's totals stay apart, for each cashier's own sales.
    markEntered($this, ['Caffe Latte' => 2, 'Brownies' => 1]);
    markEntered($this, ['Sirloin Wagyu' => 2]);
    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page
        ->where('tables.0.lines', fn ($lines) => collect($lines)->pluck('name')->all() === ['French Fries'])
        ->where('entered.obonk.orders.0.lines', ['2× Sirloin Wagyu (Medium, Black Pepper)'])
        ->where('entered.obonk.today', ['orders' => 1, 'total' => 202400 * 2])
        ->where('entered.senyawa.orders.0.lines', ['2× Caffe Latte', '1× Brownies'])
        ->where('entered.senyawa.today', ['orders' => 1, 'total' => 33000 * 2 + 27500]));
});

it('keeps dishes served off the Odoo bill at an outlet whose cashier copies orders', function () {
    recapOrder($this, makeDiningTable($this->t, ['number' => 8]), [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [16, 19]]], served: false);
    kitchenOut($this, ['Sirloin Wagyu']);

    expect(Submission::withoutTenancy()->count())->toBe(0)
        ->and(recapLine('Sirloin Wagyu')->served_at)->not->toBeNull()
        ->and(recapLine('Sirloin Wagyu')->bill_submission_id)->toBeNull();
    Queue::assertNotPushed(PushSubmissionToOdoo::class);
    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page->has('tables', 2)->where('tables.1.table', 'Meja 8'));
});

it('takes dishes off the recap once the cashier marks them entered', function () {
    markEntered($this, ['Sirloin Wagyu' => 2])->assertSessionHas('notice', 'Meja 5: 2× Sirloin Wagyu sudah dimasukkan ke kasir.');

    $line = recapLine('Sirloin Wagyu');
    expect($line->cashier_qty)->toBe(2)
        ->and($line->cashier_entered_by)->toBe($this->cashier->id)
        ->and($line->cashier_entered_at)->not->toBeNull();
    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page
        ->has('tables', 1)
        ->has('tables.0.lines', 1)
        ->where('tables.0.lines.0.name', 'French Fries'));

    markEntered($this, ['French Fries' => 1]);
    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page
        ->has('tables', 0)
        ->has('entered.obonk.orders', 1)
        ->where('entered.obonk.orders.0.table', 'Meja 5')
        ->where('entered.obonk.orders.0.by', 'Sari')
        ->where('entered.obonk.orders.0.total', 202400 * 2 + 22000)
        ->where('entered.obonk.orders.0.lines', ['2× Sirloin Wagyu (Medium, Black Pepper)', '1× French Fries'])
        ->where('entered.obonk.today', ['orders' => 1, 'total' => 202400 * 2 + 22000]));
});

it('asks the cashier to remove portions the kitchen cancelled after they were entered', function () {
    // Entered before the dishes were out (before Siap saji, the recap listed dishes once confirmed).
    GuestOrderLine::withoutTenancy()->update(['prepared_at' => null, 'served_at' => null]);
    markEntered($this, ['Sirloin Wagyu' => 2, 'French Fries' => 1]);
    [, $kitchen] = makeDevice($this->t, 'kitchen');
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468']);
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/layar/dapur/batal', [
        'line_id' => recapLine('Sirloin Wagyu')->id, 'qty' => 1, 'reason' => 'Bahan habis',
    ]);

    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page
        ->has('tables', 1)
        ->where('tables.0.lines.0', fn ($l) => $l['name'] === 'Sirloin Wagyu' && $l['enter'] === 0 && $l['remove'] === 1
            && $l['qty'] === 1 && $l['reason'] === 'Dibatalkan dapur: Bahan habis'));

    markEntered($this, ['Sirloin Wagyu' => 1])->assertSessionHas('notice', 'Meja 5: 1× Sirloin Wagyu sudah dihapus dari kasir.');
    expect(recapLine('Sirloin Wagyu')->cashier_qty)->toBe(1);
    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page->has('tables', 0));
});

it('cancels a dish on the copied bill with the manager\'s PIN, without sending anything to Odoo', function () {
    kitchenOut($this, ['Sirloin Wagyu']);
    markEntered($this, ['Sirloin Wagyu' => 2]);
    [, $station] = makeDevice($this->t, 'station');
    $this->withCookie(config('staff.device_cookie'), $station)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357']);
    $this->withCookie(config('staff.device_cookie'), $station)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->where('recent.0.billed', [['id' => recapLine('Sirloin Wagyu')->id, 'name' => 'Sirloin Wagyu', 'qty' => 2, 'kitchen' => false],
            ['id' => recapLine('French Fries')->id, 'name' => 'French Fries', 'qty' => 1, 'kitchen' => false]]));

    $this->withCookie(config('staff.device_cookie'), $station)->post('/staf/pesanan/baris/'.recapLine('Sirloin Wagyu')->id.'/batal-kasir', [
        'qty' => 1, 'reason' => 'Komplain rasa', 'manager_id' => $this->manager->id, 'pin' => '9090',
    ])->assertSessionHas('notice', 'Meja 5: 1× Sirloin Wagyu dibatalkan dari tagihan, disetujui Budi.');

    $c = GuestOrderCancellation::withoutTenancy()->sole();
    expect($c->only('stage', 'qty', 'approved_by', 'submission_id'))->toBe(['stage' => 'kasir', 'qty' => 1, 'approved_by' => $this->manager->id, 'submission_id' => null])
        ->and(Submission::withoutTenancy()->count())->toBe(0)
        ->and(recapLine('Sirloin Wagyu')->qty)->toBe(1);
    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page
        ->where('tables.0.lines.0', fn ($l) => $l['remove'] === 1 && $l['reason'] === 'Dibatalkan di tagihan: Komplain rasa'));
});

it('keeps orders confirmed before the switch on the recap, and bills orders confirmed after it', function () {
    $this->t['outlet']->forceFill(['bills_to_odoo' => true])->save();
    $later = recapOrder($this, makeDiningTable($this->t, ['number' => 7]), [['item_id' => $this->fries->id, 'qty' => 2]], served: false);
    $laterLine = GuestOrderLine::withoutTenancy()->where('guest_order_id', $later->id)->sole();
    markEntered($this, ['Sirloin Wagyu' => 2]);

    [, $kitchen] = makeDevice($this->t, 'kitchen');
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468']);
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/layar/dapur/keluar', [
        'line_ids' => GuestOrderLine::withoutTenancy()->pluck('id')->all(),
    ]);
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/siap-saji/antar', [
        'line_ids' => GuestOrderLine::withoutTenancy()->pluck('id')->all(),
    ]);

    // Only the order confirmed after the switch goes on an Odoo bill; the earlier one stays with the cashier.
    $bill = Submission::withoutTenancy()->sole();
    expect($bill->payload['line_ids'])->toBe([$laterLine->id])
        ->and(recapLine('Sirloin Wagyu')->bill_submission_id)->toBeNull();
    atCashier($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page
        ->where('manual', false)
        ->has('tables', 1)
        ->where('tables.0.lines.0.name', 'French Fries')
        ->where('tables.0.lines.0.enter', 1));
});

it('refuses more portions than the dish has', function () {
    markEntered($this, ['Sirloin Wagyu' => 3])->assertSessionHasErrors('lines.0.qty');
    expect(recapLine('Sirloin Wagyu')->cashier_qty)->toBeNull();
});

it('does not touch dishes of another outlet or orders not confirmed', function () {
    $waiting = makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 8]), [['item_id' => $this->fries->id, 'qty' => 1]]);
    $line = GuestOrderLine::withoutTenancy()->where('guest_order_id', $waiting->id)->sole();
    $elsewhere = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id]));
    GuestOrder::withoutTenancy()->whereKey($this->order->id)->update(['outlet_id' => $elsewhere->id]);

    atCashier($this)->post('/staf/kasir/catat', ['lines' => [['id' => $line->id, 'qty' => 1], ['id' => recapLine('Sirloin Wagyu')->id, 'qty' => 2]]])
        ->assertSessionHas('notice', 'Menu itu sudah tidak ada di rekap. Muat ulang layar.');
    expect($line->fresh()->cashier_qty)->toBeNull()
        ->and(recapLine('Sirloin Wagyu')->cashier_qty)->toBeNull();
});

it('shows the recap on the staff home screen with the tables still to copy', function () {
    [, $phone] = makeDevice($this->t, 'phone');
    $home = fn () => $this->withCookie(config('staff.device_cookie'), $phone)->get('/staf/beranda');
    $this->withCookie(config('staff.device_cookie'), $phone)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357']);

    $home()->assertInertia(fn ($page) => $page->where('cashier', ['open' => true, 'tables' => 1]));

    markEntered($this, ['Sirloin Wagyu' => 2, 'French Fries' => 1]);
    $this->withCookie(config('staff.device_cookie'), $phone)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357']);
    $home()->assertInertia(fn ($page) => $page->where('cashier', ['open' => true, 'tables' => 0]));

    // Back on Odoo bills with nothing left to copy, the recap leaves the home screen.
    $this->t['outlet']->forceFill(['bills_to_odoo' => true])->save();
    $home()->assertInertia(fn ($page) => $page->where('cashier', ['open' => false, 'tables' => 0]));
});
