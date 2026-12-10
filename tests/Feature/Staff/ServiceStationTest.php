<?php

use App\Models\Device;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;
use Illuminate\Support\Str;

// POS phase P3: guest orders from the QR wait at the service station. Staff confirm them with the guest (maybe with
// fewer portions) or refuse them with a reason, so a prank order never reaches the kitchen; they also mark dishes
// sold out for the rest of the day.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true])->save();
    $this->staff = makeStaff($this->t, '2468', ['name' => 'Rina', 'role' => 'service']);
    $steak = makeMenuCategory($this->t, ['name' => 'Steak']);
    // Sirloin Wagyu Rp196.900 shown (options 16-18, 19-21); Teh Rp11.000.
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $steak->id]);
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => $steak->id, 'odoo_product_id' => 106, 'name' => 'Teh Manis Es',
        'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $this->order = makeGuestOrder($this->t, $this->table, [
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 20], 'note' => 'saus dipisah'],
        ['item_id' => $this->tea->id, 'qty' => 3],
    ]);
});

function station($test, string $kind = 'station')
{
    [$device, $token] = makeDevice($test->t, $kind);
    $test->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $test->staff->id, 'pin' => '2468']);

    return [$device, $token];
}

function asStation($test, string $token)
{
    return $test->withCookie(config('staff.device_cookie'), $token);
}

function freshOrder(GuestOrder $order): GuestOrder
{
    return GuestOrder::withoutTenancy()->with(['lines' => fn ($q) => $q->withoutGlobalScopes()])->find($order->id);
}

it('opens on the orders waiting for the service station after the PIN', function () {
    [$device, $token] = makeDevice($this->t, 'station');

    asStation($this, $token)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468'])
        ->assertRedirect('/staf/pesanan');

    asStation($this, $token)->get('/staf/pesanan')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/Pesanan')
            ->where('ordering', true)
            ->has('waiting', 1)
            ->where('waiting.0.id', $this->order->id)
            ->where('waiting.0.table', 'Meja 5')
            ->where('waiting.0.total', 426800)
            ->where('waiting.0.lines.0', ['id' => $this->order->lines[0]->id, 'name' => 'Sirloin Wagyu', 'qty' => 2,
                'options' => ['Medium', 'Mushroom'], 'note' => 'saus dipisah', 'unit' => 196900])
            ->missing('waiting.0.distance_m')
            ->has('recent', 0)
            ->has('menu', 1)
            ->where('menu.0.items.1', ['id' => $this->tea->id, 'name' => 'Teh Manis Es', 'sold_out' => false, 'unavailable' => false]));
});

it('stays signed in through a shift and is not locked after each decision', function () {
    [, $token] = station($this);

    $this->travel(8)->hours();
    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => []])
        ->assertRedirect('/staf/pesanan');
    asStation($this, $token)->get('/staf/pesanan')->assertOk();
});

it('lists the oldest waiting order first and only this outlet\'s', function () {
    $this->travel(2)->minutes();
    $later = makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 7]), [['item_id' => $this->tea->id, 'qty' => 1]]);
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id]));
    $baliTable = makeDiningTable(['tenant' => $this->t['tenant'], 'outlet' => $bali]);
    $baliTea = makeMenuItem(['tenant' => $this->t['tenant'], 'outlet' => $bali], ['options' => []]);
    makeGuestOrder(['tenant' => $this->t['tenant'], 'outlet' => $bali], $baliTable, [['item_id' => $baliTea->id, 'qty' => 1]]);
    [, $token] = station($this);

    asStation($this, $token)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->has('waiting', 2)
            ->where('waiting.0.id', $this->order->id)->where('waiting.1.id', $later->id)->where('waiting.1.table', 'Meja 7'));
});

it('confirms an order for the kitchen and records who confirmed it', function () {
    [, $token] = station($this);

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => []])
        ->assertRedirect('/staf/pesanan')
        ->assertSessionHas('notice', 'Pesanan Meja 5 dikonfirmasi.');

    $order = freshOrder($this->order);
    expect($order->status)->toBe(GuestOrder::CONFIRMED)
        ->and($order->decided_by)->toBe($this->staff->id)
        ->and($order->decided_at)->not->toBeNull()
        ->and((float) $order->total)->toBe(426800.0);

    asStation($this, $token)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->has('waiting', 0)->has('recent', 1)
            ->where('recent.0.status', 'confirmed')->where('recent.0.decided_by', 'Rina'));
});

it('confirms fewer portions than ordered after checking with the guest', function () {
    [, $token] = station($this);
    [$steak, $tea] = $this->order->lines->all();

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => [
        ['id' => $steak->id, 'qty' => 1],
        ['id' => $tea->id, 'qty' => 0],
    ]])->assertRedirect('/staf/pesanan');

    $order = freshOrder($this->order);
    expect($order->status)->toBe(GuestOrder::CONFIRMED)
        ->and($order->item_count)->toBe(1)
        ->and((float) $order->total)->toBe(196900.0)
        ->and($order->lines)->toHaveCount(1)
        ->and($order->lines[0]->qty)->toBe(1)
        ->and($order->lines[0]->ordered_qty)->toBe(2);
});

it('lets the waiter write a note on a dish the guest left without one', function () {
    [, $token] = station($this);
    [$steak, $tea] = $this->order->lines->all();

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => [
        ['id' => $tea->id, 'qty' => 3, 'note' => '  gula sedikit  '],
    ]])->assertRedirect('/staf/pesanan');

    $order = freshOrder($this->order);
    expect($order->status)->toBe(GuestOrder::CONFIRMED)
        ->and($order->lines->firstWhere('id', $tea->id)->note)->toBe('gula sedikit')
        ->and($order->lines->firstWhere('id', $steak->id)->note)->toBe('saus dipisah');
});

it('keeps the guest\'s own note when the waiter sends another', function () {
    [, $token] = station($this);
    [$steak] = $this->order->lines->all();

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => [
        ['id' => $steak->id, 'qty' => 2, 'note' => 'lain'],
    ]])->assertSessionHasErrors('lines.0');

    expect(freshOrder($this->order)->status)->toBe(GuestOrder::WAITING);
});

it('does not confirm more than 20 portions or an order with nothing left', function (array $lines) {
    [, $token] = station($this);
    [$steak, $tea] = $this->order->lines->all();
    $lines = array_map(fn ($l) => ['id' => $l[0] === 'steak' ? $steak->id : ($l[0] === 'tea' ? $tea->id : 999999), 'qty' => $l[1]], $lines);

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => $lines])->assertSessionHasErrors();

    expect(freshOrder($this->order)->status)->toBe(GuestOrder::WAITING);
})->with([
    'more than 20 portions' => [[['steak', 21]]],
    'nothing left' => [[['steak', 0], ['tea', 0]]],
    'a line of another order' => [[['other', 1]]],
]);

it('refuses an order with a reason the guest sees', function () {
    [, $token] = station($this);

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/tolak", ['reason' => 'Tamu tidak ada di meja'])
        ->assertRedirect('/staf/pesanan')
        ->assertSessionHas('notice', 'Pesanan Meja 5 ditolak.');

    $order = freshOrder($this->order);
    expect($order->status)->toBe(GuestOrder::REJECTED)
        ->and($order->decision_note)->toBe('Tamu tidak ada di meja')
        ->and($order->decided_by)->toBe($this->staff->id);

    $this->get("/m/{$this->table->qr_code}/pesanan/{$order->client_ref}")
        ->assertInertia(fn ($page) => $page->where('order.status', 'rejected')->where('order.reason', 'Tamu tidak ada di meja'));
});

it('asks for a reason to refuse', function () {
    [, $token] = station($this);

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/tolak", ['reason' => ' '])->assertSessionHasErrors('reason');
    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/tolak", ['reason' => str_repeat('a', 201)])->assertSessionHasErrors('reason');

    expect(freshOrder($this->order)->status)->toBe(GuestOrder::WAITING);
});

it('decides an order only once', function () {
    [, $token] = station($this);
    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => []]);

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/tolak", ['reason' => 'Pesanan dobel'])
        ->assertRedirect('/staf/pesanan')
        ->assertSessionHas('notice', 'Pesanan Meja 5 sudah dikonfirmasi oleh Rina.');

    expect(freshOrder($this->order)->status)->toBe(GuestOrder::CONFIRMED);
});

it('shows the guest the confirmed portions', function () {
    [, $token] = station($this);
    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => [['id' => $this->order->lines[1]->id, 'qty' => 1]]]);

    $this->get("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}")
        ->assertInertia(fn ($page) => $page->where('order.status', 'confirmed')->where('order.total', 404800)
            ->where('order.lines.1.qty', 1)->where('order.lines.1.ordered_qty', 3));
});

it('does not decide another outlet\'s order', function () {
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id]));
    [, $token] = makeDevice($this->t, 'station', $bali);
    $rina = makeStaff(['tenant' => $this->t['tenant'], 'outlet' => $bali], '1357', ['name' => 'Bali']);
    asStation($this, $token)->post('/staf/masuk', ['staff_member_id' => $rina->id, 'pin' => '1357']);

    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => []])->assertNotFound();
    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/tolak", ['reason' => 'x'])->assertNotFound();

    expect(freshOrder($this->order)->status)->toBe(GuestOrder::WAITING);
});

it('marks a dish sold out until the end of the day', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 14:00', 'Asia/Jakarta'));
    [, $token] = station($this);

    asStation($this, $token)->post("/staf/menu/{$this->tea->id}/habis", ['sold_out' => true])
        ->assertSessionHas('notice', 'Teh Manis Es ditandai habis sampai tutup hari ini.');

    $tea = MenuItem::withoutTenancy()->find($this->tea->id);
    expect($tea->sold_out_until->timezone('Asia/Jakarta')->format('Y-m-d H:i'))->toBe('2026-12-02 23:59');

    $this->get("/m/{$this->table->qr_code}")
        ->assertInertia(fn ($page) => $page->where('categories.0.items.1.sold_out', true));
    $this->post("/m/{$this->table->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'client_ref' => (string) Str::uuid(), 'lines' => [['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertSessionHasErrors(['lines.0' => 'Teh Manis Es sedang habis. Hapus dari pesanan, lalu kirim lagi.']);

    // The next day it is back.
    Carbon::setTestNow(Carbon::parse('2026-12-03 08:00', 'Asia/Jakarta'));
    $this->get("/m/{$this->table->qr_code}")->assertInertia(fn ($page) => $page->where('categories.0.items.1.sold_out', false));
});

it('makes a sold-out dish available again', function () {
    [, $token] = station($this);
    asStation($this, $token)->post("/staf/menu/{$this->tea->id}/habis", ['sold_out' => true]);

    asStation($this, $token)->post("/staf/menu/{$this->tea->id}/habis", ['sold_out' => false])
        ->assertSessionHas('notice', 'Teh Manis Es tersedia lagi.');

    expect(MenuItem::withoutTenancy()->find($this->tea->id)->sold_out_until)->toBeNull();
});

it('does not mark another outlet\'s dish sold out', function () {
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id]));
    $baliTea = makeMenuItem(['tenant' => $this->t['tenant'], 'outlet' => $bali], ['options' => []]);
    [, $token] = station($this);

    asStation($this, $token)->post("/staf/menu/{$baliTea->id}/habis", ['sold_out' => true])->assertNotFound();

    expect(MenuItem::withoutTenancy()->find($baliTea->id)->sold_out_until)->toBeNull();
});

it('lets staff on a phone open the orders too', function () {
    [, $token] = station($this, 'phone');

    asStation($this, $token)->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('guestOrders', ['open' => true, 'waiting' => 1]));
    asStation($this, $token)->get('/staf/pesanan')->assertOk();
});

it('asks for the PIN first', function () {
    [, $token] = makeDevice($this->t, 'station');

    asStation($this, $token)->get('/staf/pesanan')->assertRedirect('/staf');
    asStation($this, $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['lines' => []])->assertRedirect('/staf');

    expect(freshOrder($this->order)->status)->toBe(GuestOrder::WAITING)
        ->and(GuestOrderLine::withoutTenancy()->count())->toBe(2)
        ->and(Device::withoutTenancy()->where('kind', 'station')->count())->toBe(1);
});

it('shows the outlet\'s brand on outlet screens, not the company\'s', function () {
    [, $token] = station($this);

    asStation($this, $token)->get('/staf/pesanan')->assertInertia(fn ($page) => $page->where('outletBrand', ['theme' => 'obonk', 'name' => 'Obonk']));

    $this->t['outlet']->update(['brand' => 'Bebek H. Slamet']);
    asStation($this, $token)->get('/staf/pesanan')->assertInertia(fn ($page) => $page->where('outletBrand', ['theme' => 'koki', 'name' => 'Bebek H. Slamet']));
    asStation($this, $token)->get('/staf')->assertInertia(fn ($page) => $page->where('outletBrand.theme', 'koki'));
});
