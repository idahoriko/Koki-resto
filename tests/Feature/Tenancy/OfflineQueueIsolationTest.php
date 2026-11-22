<?php

use App\Models\Outlet;
use App\Models\Submission;
use App\Staff\StaffPass;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;

// A staff pass belongs to one device of one outlet of one tenant. It never lets a queued input land anywhere else.

beforeEach(function () {
    Queue::fake();
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->staffA = makeStaff($this->a, '2468');
    $this->staffB = makeStaff($this->b, '2468', ['name' => 'Rina']);
    $this->productA = makeProduct($this->a, ['unit_cost' => 1000]);
    [$this->deviceA, $this->tokenA] = makeDevice($this->a);
    [$this->deviceB, $this->tokenB] = makeDevice($this->b);
});

function sendWith($test, string $token, string $pass)
{
    $response = $test->withCookie(config('staff.device_cookie'), $token)
        ->withHeaders(['Accept' => 'application/json', 'X-Staff-Pass' => $pass])
        ->post('/staf/waste', ['client_ref' => 'x-1', 'product_id' => $test->productA->id, 'quantity' => 1, 'reason' => 'Basi / busuk']);
    $test->flushHeaders();

    return $response;
}

function passFor(array $t, $device, $staff): string
{
    return app(CurrentTenant::class)->run($t['tenant']->id, fn () => StaffPass::issue($device, $staff));
}

it('refuses another tenant\'s staff pass on this tenant\'s device', function () {
    sendWith($this, $this->tokenA, passFor($this->b, $this->deviceB, $this->staffB))->assertUnauthorized();

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('refuses a pass made for this device naming another tenant\'s staff member', function () {
    sendWith($this, $this->tokenA, passFor($this->a, $this->deviceA, $this->staffB))->assertUnauthorized();

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('refuses a pass of one device on another device of the same tenant', function () {
    $outlet2 = app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->a['tenant']->id]));
    [$otherDevice, $otherToken] = makeDevice($this->a, 'tablet', $outlet2);

    sendWith($this, $otherToken, passFor($this->a, $this->deviceA, $this->staffA))->assertUnauthorized();

    expect(Submission::withoutTenancy()->count())->toBe(0);
});
