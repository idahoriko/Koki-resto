<?php

use App\Models\Device;
use App\Models\Submission;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    [$this->deviceB] = makeDevice($this->b);
    [, $this->tokenA] = makeDevice($this->a);
    $this->staffA = makeStaff($this->a, '2468');
});

it('hides another tenant\'s devices from back office', function () {
    makeDevice($this->a);

    $this->actingAs($this->a['user'])->get('/perangkat')
        ->assertInertia(fn ($page) => $page->has('devices', 2)->where('devices.0.outlet', $this->a['outlet']->name));
});

it('cannot revoke or re-pair another tenant\'s device', function () {
    $this->actingAs($this->a['user'])->delete("/perangkat/{$this->deviceB->id}")->assertNotFound();
    $this->actingAs($this->a['user'])->post("/perangkat/{$this->deviceB->id}/kode")->assertNotFound();

    expect(Device::withoutTenancy()->find($this->deviceB->id)->revoked_at)->toBeNull();
});

it('cannot register a device on another tenant\'s outlet', function () {
    $this->actingAs($this->a['user'])->post('/perangkat', [
        'name' => 'Tablet', 'kind' => 'tablet', 'outlet_id' => $this->b['outlet']->id,
    ])->assertSessionHasErrors('outlet_id');
});

it('does not let staff of another tenant sign in on a device', function () {
    $staffB = makeStaff($this->b, '1357');

    $this->withCookie(config('staff.device_cookie'), $this->tokenA)
        ->post('/staf/masuk', ['staff_member_id' => $staffB->id, 'pin' => '1357'])
        ->assertSessionHasErrors('staff_member_id');
});

it('rejects waste on another tenant\'s product', function () {
    $foreign = makeProduct($this->b);
    $cookie = config('staff.device_cookie');
    $this->withCookie($cookie, $this->tokenA)->post('/staf/masuk', ['staff_member_id' => $this->staffA->id, 'pin' => '2468']);

    $this->withCookie($cookie, $this->tokenA)->post('/staf/waste', [
        'client_ref' => 'x-1', 'product_id' => $foreign->id, 'quantity' => 1, 'reason' => 'Basi / busuk',
    ])->assertSessionHasErrors('product_id');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('only offers the device tenant\'s products', function () {
    makeProduct($this->a, ['name' => 'Ribs']);
    makeProduct($this->b, ['name' => 'Rendang']);
    $cookie = config('staff.device_cookie');
    $this->withCookie($cookie, $this->tokenA)->post('/staf/masuk', ['staff_member_id' => $this->staffA->id, 'pin' => '2468']);

    $this->withCookie($cookie, $this->tokenA)->get('/staf/waste')
        ->assertInertia(fn ($page) => $page->has('products', 1)->where('products.0.name', 'Ribs'));
});
