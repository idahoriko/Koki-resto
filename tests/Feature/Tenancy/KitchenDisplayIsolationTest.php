<?php

use App\Models\GuestOrderLine;
use App\Models\StaffMember;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;

// A kitchen or bar screen of one tenant never lists or marks out the dishes of another tenant.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $category = makeMenuCategory($this->b, ['station' => 'dapur']);
    $orderB = makeGuestOrder($this->b, makeDiningTable($this->b, ['number' => 9]), [
        ['item_id' => makeMenuItem($this->b, ['menu_category_id' => $category->id, 'options' => []])->id, 'qty' => 1],
    ]);
    $waiterB = makeStaff($this->b, '9999', ['name' => 'B']);
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($orderB, $waiterB, []));
    $this->lineB = GuestOrderLine::withoutTenancy()->where('guest_order_id', $orderB->id)->sole();

    $cook = makeStaff($this->a, '2468', ['name' => 'Dewi']);
    [, $this->token] = makeDevice($this->a, 'kitchen');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $cook->id, 'pin' => '2468']);
});

it('does not list another tenant\'s dishes', function () {
    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/layar/dapur')->assertOk()
        ->assertInertia(fn ($page) => $page->has('tickets', 0)->has('done', 0));
});

it('cannot mark another tenant\'s dish out or back', function () {
    $as = fn () => $this->withCookie(config('staff.device_cookie'), $this->token);

    $as()->post('/staf/layar/dapur/keluar', ['line_ids' => [$this->lineB->id]]);
    expect(GuestOrderLine::withoutTenancy()->find($this->lineB->id)->prepared_at)->toBeNull();

    GuestOrderLine::withoutTenancy()->whereKey($this->lineB->id)->update(['prepared_at' => now(), 'prepared_by' => StaffMember::withoutTenancy()->where('name', 'B')->value('id')]);
    $as()->post('/staf/layar/dapur/kembalikan', ['line_ids' => [$this->lineB->id]]);
    expect(GuestOrderLine::withoutTenancy()->find($this->lineB->id)->prepared_at)->not->toBeNull();
});
