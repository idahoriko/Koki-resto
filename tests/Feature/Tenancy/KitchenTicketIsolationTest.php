<?php

use App\Models\Device;
use App\Models\KitchenTicket;
use App\Ordering\DecideGuestOrder;
use App\Ordering\KitchenTickets;
use App\Tenancy\CurrentTenant;

// A printer device of one tenant never gets, marks printed, or reprints the kitchen tickets of another tenant, and
// the back office cannot switch another tenant's outlet to printed tickets.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->b['outlet']->forceFill(['kitchen_tickets' => true])->save();
    $this->orderB = makeGuestOrder($this->b, makeDiningTable($this->b, ['number' => 9]), [
        ['item_id' => makeMenuItem($this->b, ['menu_category_id' => makeMenuCategory($this->b)->id, 'options' => []])->id, 'qty' => 1],
    ]);
    $waiterB = makeStaff($this->b, '9999', ['name' => 'B']);
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($this->orderB, $waiterB, []));
    $this->ticketB = KitchenTicket::withoutTenancy()->sole();

    $staff = makeStaff($this->a, '1357', ['name' => 'Rina']);
    [, $this->token] = makeDevice($this->a, 'printer');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $staff->id, 'pin' => '1357']);
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/printer/stasiun', ['stations' => ['dapur', 'bar']]);
    $this->as = fn () => $this->withCredentials()->withCookie(config('staff.device_cookie'), $this->token);
});

it('does not list another tenant\'s tickets for reprinting', function () {
    $device = Device::withoutTenancy()->where('tenant_id', $this->a['tenant']->id)->where('kind', 'printer')->sole();
    expect(app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => app(KitchenTickets::class)->recent(Device::find($device->id))))->toHaveCount(0);
});

it('does not hand out or mark another tenant\'s tickets', function () {
    expect(($this->as)()->postJson('/staf/printer/antrean', ['connected' => ['dapur', 'bar']])->assertOk()->json('tickets'))->toBe([]);
    // Nor sound for them: another tenant's tickets never wait for this device's printers.
    expect(($this->as)()->postJson('/staf/printer/antrean', ['connected' => []])->json('waiting'))->toBe([]);

    ($this->as)()->postJson('/staf/printer/tercetak', ['ids' => [$this->ticketB->id]])->assertJson(['printed' => 0]);
    expect($this->ticketB->fresh()->printed_at)->toBeNull();

    // Printed again after a drop: not another tenant's ticket, even one already printed.
    $this->ticketB->forceFill(['printed_at' => now()])->save();
    ($this->as)()->postJson('/staf/printer/cetak-lagi', ['ids' => [$this->ticketB->id]])->assertJson(['made' => 0]);
    expect(KitchenTicket::withoutTenancy()->count())->toBe(1);
});

it('cannot reprint another tenant\'s order or switch its outlet', function () {
    $manager = makeStaff($this->a, '9090', ['name' => 'Budi', 'role' => 'lead']);
    ($this->as)()->post("/staf/pesanan/{$this->orderB->id}/cetak-ulang", ['manager_id' => $manager->id, 'pin' => '9090'])->assertNotFound();
    ($this->as)()->post('/staf/printer/cetak-ulang', ['order_id' => $this->orderB->id, 'station' => 'dapur', 'manager_id' => $manager->id, 'pin' => '9090'])
        ->assertNotFound();
    expect(KitchenTicket::withoutTenancy()->count())->toBe(1);

    $this->actingAs($this->a['user'])->patch("/meja/tiket/{$this->b['outlet']->id}", ['on' => false])->assertNotFound();
    expect($this->b['outlet']->fresh()->kitchen_tickets)->toBeTrue();
});
