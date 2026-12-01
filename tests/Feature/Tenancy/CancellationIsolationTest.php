<?php

use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\CheckTableBills;
use App\Tenancy\CurrentTenant;

// Cancellations belong to one tenant: the report never shows another tenant's, an outlet id from the browser cannot
// reach another tenant's, and a guest cannot cancel another tenant's order through their own table's QR.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->b['outlet']->update(['name' => 'Outlet B']);
    $this->orderB = makeGuestOrder($this->b, makeDiningTable($this->b), [['item_id' => makeMenuItem($this->b, ['options' => []])->id, 'qty' => 1]]);
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => GuestOrderCancellation::create([
        'outlet_id' => $this->b['outlet']->id, 'guest_order_id' => $this->orderB->id, 'stage' => 'dapur', 'name' => 'Rahasia B',
        'qty' => 1, 'value' => 50000, 'happened_at' => now(),
    ]));
});

it('does not show another tenant\'s cancellations, even by outlet id', function () {
    $this->actingAs($this->a['user'])->get('/pembatalan')->assertOk()
        ->assertInertia(fn ($page) => $page->has('rows', 0)->where('total', 0)->has('outlets', 1));
    $this->actingAs($this->a['user'])->get("/pembatalan?outlet={$this->b['outlet']->id}")
        ->assertInertia(fn ($page) => $page->where('outlet', null)->has('rows', 0));
    expect($this->actingAs($this->a['user'])->get('/pembatalan/unduh')->streamedContent())->not->toContain('Rahasia B');
});

it('does not let a guest cancel another tenant\'s order through their table', function () {
    $tableA = makeDiningTable($this->a);

    $this->post("/m/{$tableA->qr_code}/pesanan/{$this->orderB->client_ref}/batal")->assertNotFound();

    expect(GuestOrder::withoutTenancy()->find($this->orderB->id)->status)->toBe(GuestOrder::WAITING);
});

it('does not let another tenant\'s service station cancel a dish on this tenant\'s bill', function () {
    $lineB = GuestOrderLine::withoutTenancy()->where('guest_order_id', $this->orderB->id)->sole();
    $lineB->forceFill(['billed_at' => now(), 'odoo_order_id' => 1, 'odoo_line_id' => 1])->save();
    $waiterA = makeStaff($this->a, '1357', ['name' => 'Rina']);
    $managerA = makeStaff($this->a, '9090', ['name' => 'Budi', 'role' => 'lead']);
    [, $token] = makeDevice($this->a, 'station');
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $waiterA->id, 'pin' => '1357']);

    $this->withCookie(config('staff.device_cookie'), $token)->post("/staf/pesanan/baris/{$lineB->id}/batal-kasir", [
        'qty' => 1, 'reason' => 'Tamu batal', 'manager_id' => $managerA->id, 'pin' => '9090',
    ])->assertNotFound();

    expect(GuestOrderLine::withoutTenancy()->find($lineB->id)->qty)->toBe(1);
});

it('checks only the tenant\'s own bills in Odoo', function () {
    $lineB = GuestOrderLine::withoutTenancy()->where('guest_order_id', $this->orderB->id)->sole();
    $lineB->forceFill(['billed_at' => now(), 'odoo_order_id' => 1, 'odoo_line_id' => 999])->save();
    $this->app->instance(OdooGateway::class, new FakeOdooGateway);

    $found = app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => app(CheckTableBills::class)->forTenant());

    expect($found)->toBe(0)
        ->and(GuestOrderLine::withoutTenancy()->find($lineB->id)->cancelled_at)->toBeNull();
});
