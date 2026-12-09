<?php

use App\Models\GuestOrderLine;
use App\Models\Outlet;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;

// The cashier's recap of one tenant never lists or marks the dishes of another tenant, and back office cannot switch
// another tenant's outlet between Odoo bills and copying by hand.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->b['outlet']->forceFill(['bills_to_odoo' => false])->save();
    $orderB = makeGuestOrder($this->b, makeDiningTable($this->b, ['number' => 9]), [
        ['item_id' => makeMenuItem($this->b, ['options' => []])->id, 'qty' => 1],
    ]);
    $waiterB = makeStaff($this->b, '9999', ['name' => 'B']);
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($orderB, $waiterB, []));
    $this->lineB = GuestOrderLine::withoutTenancy()->where('guest_order_id', $orderB->id)->sole();

    $this->a['outlet']->forceFill(['bills_to_odoo' => false])->save();
    $cashier = makeStaff($this->a, '8080', ['name' => 'Sari']);
    [, $this->token] = makeDevice($this->a, 'cashier');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $cashier->id, 'pin' => '8080']);
});

it('does not list another tenant\'s dishes', function () {
    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/kasir')->assertOk()
        ->assertInertia(fn ($page) => $page->has('tables', 0)->has('entered.obonk.orders', 0));
});

it('cannot mark another tenant\'s dish entered', function () {
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/kasir/catat', ['lines' => [['id' => $this->lineB->id, 'qty' => 1]]]);

    expect(GuestOrderLine::withoutTenancy()->find($this->lineB->id)->cashier_qty)->toBeNull();
});

it('cannot switch billing of another tenant\'s outlet', function () {
    $this->actingAs($this->a['user'])->patch("/meja/tagihan/{$this->b['outlet']->id}", ['on' => true])->assertNotFound();

    expect(Outlet::withoutTenancy()->find($this->b['outlet']->id)->bills_to_odoo)->toBeFalse();
});
