<?php

use App\Models\GuestOrder;
use Illuminate\Support\Str;

// Changing an order before the service station confirms it: the guest edits it from their phone while it waits;
// the waiter adds dishes or portions at the table when confirming. Prices always come from the menu.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true])->save();
    $this->staff = makeStaff($this->t, '2468', ['name' => 'Rina', 'role' => 'service']);
    $steak = makeMenuCategory($this->t, ['name' => 'Steak']);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $steak->id]);
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => $steak->id, 'odoo_product_id' => 106, 'name' => 'Teh Manis Es',
        'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $this->order = makeGuestOrder($this->t, $this->table, [['item_id' => $this->tea->id, 'qty' => 3]]);
    $this->edit = fn (array $lines, int $revision = 0, $table = null) => $this->put(
        '/m/'.($table ?? $this->table)->qr_code."/pesanan/{$this->order->client_ref}", ['revision' => $revision, 'lines' => $lines]);
});

function editedOrder(GuestOrder $order): GuestOrder
{
    return GuestOrder::withoutTenancy()->with(['lines' => fn ($q) => $q->withoutGlobalScopes()])->find($order->id);
}

function signInStation($test): string
{
    [, $token] = makeDevice($test->t, 'station');
    $test->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $test->staff->id, 'pin' => '2468']);

    return $token;
}

it('lets the guest replace the dishes of an order that still waits, priced from the menu', function () {
    ($this->edit)([
        ['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [17, 21], 'note' => 'well', 'price' => 1],
        ['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []],
    ])->assertRedirect("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}");

    $order = editedOrder($this->order);
    expect($order->status)->toBe(GuestOrder::WAITING)
        ->and($order->revision)->toBe(1)
        ->and($order->revised_at)->not->toBeNull()
        ->and($order->item_count)->toBe(2)
        ->and((float) $order->total)->toBe(213400.0)
        ->and($order->lines)->toHaveCount(2)
        ->and((float) $order->lines[0]->display_price)->toBe(202400.0)
        ->and($order->lines[0]->ordered_qty)->toBe(1);

    $this->get("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}")
        ->assertInertia(fn ($page) => $page->where('order.can_edit', true)->where('order.revision', 1)
            ->where('order.lines.0.item_id', $this->sirloin->id)->where('order.lines.0.option_ids', [17, 21]));
});

it('refuses an edit made from an older page', function () {
    ($this->edit)([['item_id' => $this->tea->id, 'qty' => 2, 'option_ids' => []]])->assertRedirect();

    ($this->edit)([['item_id' => $this->tea->id, 'qty' => 5, 'option_ids' => []]], 0)->assertSessionHasErrors('order');

    expect(editedOrder($this->order)->lines[0]->qty)->toBe(2);
});

it('does not let the guest change an order once the service station decided it', function (string $status) {
    $this->order->forceFill(['status' => $status])->save();

    ($this->edit)([['item_id' => $this->tea->id, 'qty' => 9, 'option_ids' => []]])->assertSessionHasErrors('order');

    expect(editedOrder($this->order)->lines[0]->qty)->toBe(3);
})->with([GuestOrder::CONFIRMED, GuestOrder::REJECTED, GuestOrder::CANCELLED]);

it('checks the edited dishes like a new order', function () {
    ($this->edit)([['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [17]]])->assertSessionHasErrors();
    ($this->edit)([])->assertSessionHasErrors('lines');

    expect(editedOrder($this->order)->revision)->toBe(0);
});

it('edits an order only through the QR of its own table', function () {
    $other = makeDiningTable($this->t, ['number' => 6]);

    ($this->edit)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]], 0, $other)->assertNotFound();

    expect(editedOrder($this->order)->lines[0]->qty)->toBe(3);
});

it('lets the waiter add portions and dishes when confirming', function () {
    $token = signInStation($this);
    $tea = $this->order->lines[0];

    $this->withCookie(config('staff.device_cookie'), $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", [
        'revision' => 0,
        'lines' => [['id' => $tea->id, 'qty' => 4]],
        'added' => [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [16, 20], 'note' => null, 'price' => 1]],
    ])->assertRedirect('/staf/pesanan')->assertSessionHasNoErrors();

    $order = editedOrder($this->order);
    expect($order->status)->toBe(GuestOrder::CONFIRMED)
        ->and($order->item_count)->toBe(5)
        ->and((float) $order->total)->toBe(44000.0 + 196900.0)
        ->and($order->lines)->toHaveCount(2)
        ->and($order->lines[0]->qty)->toBe(4)
        ->and($order->lines[0]->ordered_qty)->toBe(3)
        ->and($order->lines[1]->name)->toBe('Sirloin Wagyu')
        ->and($order->lines[1]->ordered_qty)->toBe(0)
        ->and($order->lines[1]->added_by)->toBe($this->staff->id)
        ->and($order->lines[1]->station)->toBe('dapur')
        ->and(Str::isUuid($order->lines[1]->uuid))->toBeTrue();
});

it('stops the waiter confirming an order the guest changed meanwhile', function () {
    $token = signInStation($this);
    ($this->edit)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]])->assertRedirect();

    $this->withCookie(config('staff.device_cookie'), $token)
        ->post("/staf/pesanan/{$this->order->id}/konfirmasi", ['revision' => 0, 'lines' => []])
        ->assertSessionHasErrors('revision');

    expect(editedOrder($this->order)->status)->toBe(GuestOrder::WAITING);
});

it('checks dishes the waiter adds against the outlet\'s menu', function () {
    $token = signInStation($this);
    $foreign = makeMenuItem(makeTenant('Lain'), ['odoo_product_id' => 300, 'options' => []]);
    $this->sirloin->update(['sold_out_until' => now()->addHour()]);

    foreach ([$foreign->id, $this->sirloin->id] as $id) {
        $this->withCookie(config('staff.device_cookie'), $token)->post("/staf/pesanan/{$this->order->id}/konfirmasi", [
            'added' => [['item_id' => $id, 'qty' => 1, 'option_ids' => [16, 20]]],
        ])->assertSessionHasErrors();
    }

    expect(editedOrder($this->order)->status)->toBe(GuestOrder::WAITING);
});
