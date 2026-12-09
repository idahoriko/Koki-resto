<?php

use App\Models\GuestOrder;
use App\Models\MenuItem;

// The service station of one tenant never sees, confirms, refuses, or marks sold out anything of another tenant.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $teaB = makeMenuItem($this->b, ['name' => 'Teh B', 'options' => []]);
    $this->teaB = $teaB;
    $this->orderB = makeGuestOrder($this->b, makeDiningTable($this->b, ['number' => 9]), [['item_id' => $teaB->id, 'qty' => 1]]);
    $this->staffA = makeStaff($this->a, '2468', ['name' => 'Rina']);
    [, $this->tokenA] = makeDevice($this->a, 'station');
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->post('/staf/masuk', ['staff_member_id' => $this->staffA->id, 'pin' => '2468']);
});

it('does not list another tenant\'s orders or menu', function () {
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->get('/staf/pesanan')->assertOk()
        ->assertInertia(fn ($page) => $page->has('waiting', 0)->has('recent', 0)->has('menu', 0)->has('dishes', 0));
});

it('cannot decide another tenant\'s order or mark its dish sold out', function () {
    $as = fn () => $this->withCookie(config('staff.device_cookie'), $this->tokenA);

    $as()->post("/staf/pesanan/{$this->orderB->id}/konfirmasi", ['lines' => []])->assertNotFound();
    $as()->post("/staf/pesanan/{$this->orderB->id}/tolak", ['reason' => 'Pesanan dobel'])->assertNotFound();
    $as()->post("/staf/menu/{$this->teaB->id}/habis", ['sold_out' => true])->assertNotFound();

    expect(GuestOrder::withoutTenancy()->find($this->orderB->id)->status)->toBe(GuestOrder::WAITING)
        ->and(MenuItem::withoutTenancy()->find($this->teaB->id)->sold_out_until)->toBeNull();
});

it('cannot add another tenant\'s dish to its own order when confirming', function () {
    $teaA = makeMenuItem($this->a, ['name' => 'Teh A', 'options' => []]);
    $orderA = makeGuestOrder($this->a, makeDiningTable($this->a, ['number' => 1]), [['item_id' => $teaA->id, 'qty' => 1]]);

    $this->withCookie(config('staff.device_cookie'), $this->tokenA)
        ->post("/staf/pesanan/{$orderA->id}/konfirmasi", ['added' => [['item_id' => $this->teaB->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertSessionHasErrors('added.0');

    expect(GuestOrder::withoutTenancy()->find($orderA->id)->status)->toBe(GuestOrder::WAITING);
});

it('does not let a guest edit another tenant\'s order through its own table', function () {
    $tableA = makeDiningTable($this->a, ['number' => 2]);

    $this->put("/m/{$tableA->qr_code}/pesanan/{$this->orderB->client_ref}", ['revision' => 0, 'lines' => [['item_id' => $this->teaB->id, 'qty' => 5, 'option_ids' => []]]])
        ->assertNotFound();

    expect(GuestOrder::withoutTenancy()->find($this->orderB->id)->revision)->toBe(0);
});
