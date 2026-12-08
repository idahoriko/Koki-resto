<?php

use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;

// POS phase P4: dishes of confirmed guest orders show on the kitchen or the bar screen, by the station of their menu
// category, oldest first, until staff mark them out. No paper tickets; "out" is what later goes on the table's bill.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true])->save();
    $this->cook = makeStaff($this->t, '2468', ['name' => 'Dewi', 'role' => 'kitchen']);
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    $this->steaks = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $this->drinks = makeMenuCategory($this->t, ['name' => 'Minuman', 'station' => 'bar', 'sequence' => 3]);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $this->steaks->id]);
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => $this->drinks->id, 'odoo_product_id' => 106, 'name' => 'Teh Manis Es',
        'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $this->order = makeGuestOrder($this->t, $this->table, [
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 20], 'note' => 'saus dipisah'],
        ['item_id' => $this->tea->id, 'qty' => 3],
    ]);
    confirmGuestOrder($this);
});

function confirmGuestOrder($test, ?GuestOrder $order = null): void
{
    app(CurrentTenant::class)->run($test->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($order ?? $test->order, $test->waiter, []));
}

function kitchenScreen($test, string $kind = 'kitchen'): string
{
    [, $token] = makeDevice($test->t, $kind);
    $test->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $test->cook->id, 'pin' => '2468']);

    return $token;
}

function onScreen($test, string $token)
{
    return $test->withCookie(config('staff.device_cookie'), $token);
}

function kitchenLine(string $name): GuestOrderLine
{
    return GuestOrderLine::withoutTenancy()->where('name', $name)->latest('id')->firstOrFail();
}

it('opens the kitchen and bar screens on their own station after the PIN', function () {
    [, $kitchen] = makeDevice($this->t, 'kitchen');
    onScreen($this, $kitchen)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468'])->assertRedirect('/staf/layar/dapur');

    [, $bar] = makeDevice($this->t, 'bar');
    onScreen($this, $bar)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468'])->assertRedirect('/staf/layar/bar');
});

it('routes each dish to the station of its menu category when ordered', function () {
    expect(kitchenLine('Sirloin Wagyu')->station)->toBe('dapur')
        ->and(kitchenLine('Teh Manis Es')->station)->toBe('bar');

    // Moving the category later does not move dishes already ordered.
    MenuCategory::withoutTenancy()->whereKey($this->drinks->id)->update(['station' => 'dapur']);
    expect(kitchenLine('Teh Manis Es')->station)->toBe('bar');
});

it('shows the kitchen only confirmed dishes for the kitchen, oldest first', function () {
    $steak = kitchenLine('Sirloin Wagyu');
    $this->travel(3)->minutes();
    makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 7]), [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [16, 19]]]);
    $later = makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 8]), [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [18, 21]]]);
    confirmGuestOrder($this, $later);
    $token = kitchenScreen($this);

    onScreen($this, $token)->get('/staf/layar/dapur')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/Layar')
            ->where('station', 'dapur')
            ->has('tickets', 2)
            ->where('tickets.0.table', 'Meja 5')
            ->where('tickets.0.confirmed_by', 'Rina')
            ->has('tickets.0.lines', 1)
            ->where('tickets.0.lines.0', ['id' => $steak->id, 'name' => 'Sirloin Wagyu', 'qty' => 2,
                'options' => ['Medium', 'Mushroom'], 'note' => 'saus dipisah'])
            ->where('tickets.1.table', 'Meja 8')
            ->has('done', 0));
});

it('shows the bar only the drinks', function () {
    $token = kitchenScreen($this, 'bar');

    onScreen($this, $token)->get('/staf/layar/bar')
        ->assertInertia(fn ($page) => $page->where('station', 'bar')->has('tickets', 1)
            ->has('tickets.0.lines', 1)->where('tickets.0.lines.0.name', 'Teh Manis Es')->where('tickets.0.lines.0.qty', 3));
});

it('gives Senyawa its own barista and pastry screens', function () {
    $coffee = makeMenuCategory($this->t, ['name' => 'Espresso Base', 'station' => 'barista', 'sequence' => 4]);
    $cakes = makeMenuCategory($this->t, ['name' => 'Dessert', 'station' => 'pastry', 'sequence' => 5]);
    $latte = makeMenuItem($this->t, ['menu_category_id' => $coffee->id, 'odoo_product_id' => 301, 'name' => 'Caffe Latte', 'options' => []]);
    $cake = makeMenuItem($this->t, ['menu_category_id' => $cakes->id, 'odoo_product_id' => 302, 'name' => 'Cheese Cake', 'options' => []]);
    confirmGuestOrder($this, makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 8]), [
        ['item_id' => $latte->id, 'qty' => 2], ['item_id' => $cake->id, 'qty' => 1],
    ]));

    [, $barista] = makeDevice($this->t, 'barista');
    onScreen($this, $barista)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468'])->assertRedirect('/staf/layar/barista');
    onScreen($this, $barista)->get('/staf/layar/barista')
        ->assertInertia(fn ($page) => $page->where('station', 'barista')->where('title', 'Layar barista')->has('tickets', 1)
            ->where('tickets.0.lines.0.name', 'Caffe Latte')->has('tickets.0.lines', 1));

    [, $pastry] = makeDevice($this->t, 'pastry');
    onScreen($this, $pastry)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468'])->assertRedirect('/staf/layar/pastry');
    onScreen($this, $pastry)->post('/staf/layar/pastry/keluar', ['line_ids' => [kitchenLine('Cheese Cake')->id, kitchenLine('Caffe Latte')->id]]);
    expect(kitchenLine('Cheese Cake')->prepared_at)->not->toBeNull()
        ->and(kitchenLine('Caffe Latte')->prepared_at)->toBeNull();
    onScreen($this, $pastry)->get('/staf/layar/dapur')->assertOk()
        ->assertInertia(fn ($page) => $page->where('tickets.0.lines.0.name', 'Sirloin Wagyu'));
});

it('marks dishes out and records who and when', function () {
    $token = kitchenScreen($this);
    $steak = kitchenLine('Sirloin Wagyu');

    onScreen($this, $token)->post('/staf/layar/dapur/keluar', ['line_ids' => [$steak->id]])
        ->assertRedirect()
        ->assertSessionHas('notice', 'Meja 5: 2× Sirloin Wagyu keluar.');

    expect(kitchenLine('Sirloin Wagyu')->prepared_at)->not->toBeNull()
        ->and(kitchenLine('Sirloin Wagyu')->prepared_by)->toBe($this->cook->id)
        ->and(kitchenLine('Teh Manis Es')->prepared_at)->toBeNull();

    onScreen($this, $token)->get('/staf/layar/dapur')
        ->assertInertia(fn ($page) => $page->has('tickets', 0)->has('done', 1)->where('done.0.table', 'Meja 5')
            ->where('done.0.lines.0', ['id' => $steak->id, 'name' => 'Sirloin Wagyu', 'qty' => 2]));
});

it('does not mark dishes of another station, another outlet, or an order not confirmed', function () {
    $waiting = makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 7]), [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [16, 19]]]);
    $waitingLine = GuestOrderLine::withoutTenancy()->where('guest_order_id', $waiting->id)->sole();
    $other = makeTenant('Lain');
    $otherOrder = makeGuestOrder($other, makeDiningTable($other), [['item_id' => makeMenuItem($other, ['options' => []])->id, 'qty' => 1]]);
    $otherLine = GuestOrderLine::withoutTenancy()->where('guest_order_id', $otherOrder->id)->sole();
    $token = kitchenScreen($this);

    onScreen($this, $token)->post('/staf/layar/dapur/keluar', ['line_ids' => [kitchenLine('Teh Manis Es')->id, $waitingLine->id, $otherLine->id]])
        ->assertSessionHas('notice', 'Menu itu sudah keluar atau bukan untuk layar ini.');

    expect(GuestOrderLine::withoutTenancy()->whereNotNull('prepared_at')->count())->toBe(0);
});

it('puts a dish back on the screen after a wrong tap', function () {
    $token = kitchenScreen($this);
    $steak = kitchenLine('Sirloin Wagyu');
    onScreen($this, $token)->post('/staf/layar/dapur/keluar', ['line_ids' => [$steak->id]]);

    onScreen($this, $token)->post('/staf/layar/dapur/kembalikan', ['line_ids' => [$steak->id]])
        ->assertSessionHas('notice', 'Meja 5: 2× Sirloin Wagyu kembali ke antrian.');

    expect(kitchenLine('Sirloin Wagyu'))->prepared_at->toBeNull()->prepared_by->toBeNull();
});

it('keeps a dish out once it has been out for a while', function () {
    $token = kitchenScreen($this);
    $steak = kitchenLine('Sirloin Wagyu');
    onScreen($this, $token)->post('/staf/layar/dapur/keluar', ['line_ids' => [$steak->id]]);
    $this->travel(31)->minutes();

    onScreen($this, $token)->post('/staf/layar/dapur/kembalikan', ['line_ids' => [$steak->id]])
        ->assertSessionHas('notice', 'Menu itu sudah terlalu lama keluar untuk dikembalikan.');

    expect(kitchenLine('Sirloin Wagyu')->prepared_at)->not->toBeNull();
    onScreen($this, $token)->get('/staf/layar/dapur')->assertInertia(fn ($page) => $page->has('done', 0));
});

it('tells the guest which dishes are out', function () {
    $token = kitchenScreen($this);
    onScreen($this, $token)->post('/staf/layar/dapur/keluar', ['line_ids' => [kitchenLine('Sirloin Wagyu')->id]]);

    $this->get("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}")
        ->assertInertia(fn ($page) => $page->where('order.lines.0.ready', true)->where('order.lines.1.ready', false));
});

it('only knows the kitchen and the bar', function () {
    $token = kitchenScreen($this);

    onScreen($this, $token)->get('/staf/layar/kasir')->assertNotFound();
});

it('asks for the PIN first', function () {
    [, $token] = makeDevice($this->t, 'kitchen');

    onScreen($this, $token)->get('/staf/layar/dapur')->assertRedirect('/staf');
    onScreen($this, $token)->post('/staf/layar/dapur/keluar', ['line_ids' => [kitchenLine('Sirloin Wagyu')->id]])->assertRedirect('/staf');

    expect(kitchenLine('Sirloin Wagyu')->prepared_at)->toBeNull();
});

describe('cancelling in the kitchen', function () {
    beforeEach(function () {
        $this->token = kitchenScreen($this);
        $this->cancel = fn (array $data) => onScreen($this, $this->token)->post('/staf/layar/dapur/batal', [
            'line_id' => kitchenLine('Sirloin Wagyu')->id, 'qty' => 1, 'reason' => 'Bahan habis', ...$data,
        ]);
    });

    it('cancels portions of a dish not out yet, with a reason the guest sees', function () {
        ($this->cancel)([])->assertSessionHas('notice', 'Meja 5: 1× Sirloin Wagyu dibatalkan (Bahan habis).');

        expect(kitchenLine('Sirloin Wagyu'))->qty->toBe(1)->ordered_qty->toBe(2)->cancelled_at->toBeNull()
            ->and((float) GuestOrder::withoutTenancy()->find($this->order->id)->total)->toBe(196900.0 + 33000.0);
        $c = GuestOrderCancellation::withoutTenancy()->sole();
        expect($c->only('stage', 'name', 'qty', 'reason', 'cancelled_by'))->toBe(['stage' => 'dapur', 'name' => 'Sirloin Wagyu', 'qty' => 1,
            'reason' => 'Bahan habis', 'cancelled_by' => $this->cook->id])
            ->and((float) $c->value)->toBe(196900.0);

        $this->get("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}")
            ->assertInertia(fn ($page) => $page->where('order.lines.0.qty', 1)
                ->where('order.lines.0.cancelled', [['qty' => 1, 'by' => 'dapur', 'reason' => 'Bahan habis']]));
    });

    it('takes a dish off the screen once every portion is cancelled, and marks it sold out on request', function () {
        ($this->cancel)(['qty' => 2, 'sold_out' => true])->assertSessionHas('notice', 'Meja 5: 2× Sirloin Wagyu dibatalkan (Bahan habis). Ditandai habis hari ini.');

        expect(kitchenLine('Sirloin Wagyu'))->qty->toBe(0)->cancelled_at->not->toBeNull()
            ->and(MenuItem::withoutTenancy()->find($this->sirloin->id)->isSoldOut())->toBeTrue();
        onScreen($this, $this->token)->get('/staf/layar/dapur')->assertInertia(fn ($page) => $page->has('tickets', 0));
        onScreen($this, $this->token)->post('/staf/layar/dapur/keluar', ['line_ids' => [kitchenLine('Sirloin Wagyu')->id]])
            ->assertSessionHas('notice', 'Menu itu sudah keluar atau bukan untuk layar ini.');
    });

    it('lets only kitchen and bar staff cancel', function () {
        $waiterToken = (function () {
            [, $token] = makeDevice($this->t, 'kitchen');
            onScreen($this, $token)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357']);

            return $token;
        })();

        onScreen($this, $waiterToken)->get('/staf/layar/dapur')->assertInertia(fn ($page) => $page->where('canCancel', false));
        onScreen($this, $waiterToken)->post('/staf/layar/dapur/batal', ['line_id' => kitchenLine('Sirloin Wagyu')->id, 'qty' => 1, 'reason' => 'Tamu batal'])
            ->assertSessionHas('notice', 'Pembatalan di dapur hanya oleh koki atau bartender.');

        expect(kitchenLine('Sirloin Wagyu')->qty)->toBe(2);
    });

    it('does not cancel a dish already out, more portions than ordered, or another station\'s dish', function () {
        ($this->cancel)(['qty' => 3])->assertSessionHas('notice', 'Paling banyak 2 porsi Sirloin Wagyu yang bisa dibatalkan.');
        onScreen($this, $this->token)->post('/staf/layar/dapur/batal', ['line_id' => kitchenLine('Teh Manis Es')->id, 'qty' => 1, 'reason' => 'x'])
            ->assertSessionHas('notice', 'Menu itu bukan untuk layar ini.');
        onScreen($this, $this->token)->post('/staf/layar/dapur/keluar', ['line_ids' => [kitchenLine('Sirloin Wagyu')->id]]);
        ($this->cancel)([])->assertSessionHas('notice', 'Menu itu sudah keluar, sudah dibatalkan, atau belum masuk dapur.');

        expect(GuestOrderCancellation::withoutTenancy()->count())->toBe(0);
    });

    it('asks for a reason', function () {
        ($this->cancel)(['reason' => ''])->assertSessionHasErrors('reason');
    });
});
