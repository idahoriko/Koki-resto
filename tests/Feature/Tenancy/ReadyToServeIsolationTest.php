<?php

use App\Models\GuestOrderLine;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;

// The Siap saji screen of one tenant never lists, serves, or puts back the dishes of another tenant.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $orderB = makeGuestOrder($this->b, makeDiningTable($this->b, ['number' => 9]), [
        ['item_id' => makeMenuItem($this->b, ['menu_category_id' => makeMenuCategory($this->b)->id, 'options' => []])->id, 'qty' => 1],
    ]);
    $waiterB = makeStaff($this->b, '9999', ['name' => 'B']);
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($orderB, $waiterB, []));
    $this->lineB = GuestOrderLine::withoutTenancy()->where('guest_order_id', $orderB->id)->sole();
    GuestOrderLine::withoutTenancy()->whereKey($this->lineB->id)->update(['prepared_at' => now()]);

    $waiter = makeStaff($this->a, '1357', ['name' => 'Rina']);
    [, $this->token] = makeDevice($this->a, 'phone');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $waiter->id, 'pin' => '1357']);
});

it('does not list another tenant\'s dishes', function () {
    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/siap-saji')->assertOk()
        ->assertInertia(fn ($page) => $page->has('tickets', 0)->has('done', 0));
    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->where('ready.dishes', 0));
});

it('cannot serve another tenant\'s dish or put it back', function () {
    $as = fn () => $this->withCookie(config('staff.device_cookie'), $this->token);

    $as()->post('/staf/siap-saji/antar', ['line_ids' => [$this->lineB->id]]);
    expect(GuestOrderLine::withoutTenancy()->find($this->lineB->id)->served_at)->toBeNull();

    GuestOrderLine::withoutTenancy()->whereKey($this->lineB->id)->update(['served_at' => now()]);
    $as()->post('/staf/siap-saji/kembalikan', ['line_ids' => [$this->lineB->id]]);
    expect(GuestOrderLine::withoutTenancy()->find($this->lineB->id)->served_at)->not->toBeNull();
});
