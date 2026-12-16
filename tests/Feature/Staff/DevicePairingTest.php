<?php

use App\Models\Device;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->t = makeTenant();
});

function registerDevice($test, string $kind = 'tablet'): array
{
    $test->actingAs($test->t['user'])->post('/perangkat', [
        'name' => 'Tablet dapur',
        'kind' => $kind,
        'outlet_id' => $test->t['outlet']->id,
    ])->assertRedirect('/perangkat');

    return session('pairing');
}

it('lets back office register a device and shows a pairing code once', function () {
    $pairing = registerDevice($this);

    expect($pairing['code'])->toHaveLength(8);
    $device = Device::withoutTenancy()->sole();
    expect($device->tenant_id)->toBe($this->t['tenant']->id)
        ->and($device->pairing_code_hash)->not->toBe($pairing['code']);
});

it('pairs a device with a valid code and sets the device cookie', function () {
    $code = registerDevice($this)['code'];
    auth()->logout();

    $response = $this->post('/staf/pasang', ['code' => strtolower(substr($code, 0, 4).'-'.substr($code, 4))])
        ->assertRedirect('/staf');

    $response->assertCookie(config('staff.device_cookie'));
    expect(Device::withoutTenancy()->sole())
        ->token_hash->not->toBeNull()
        ->pairing_code_hash->toBeNull();
});

it('does not accept a pairing code twice', function () {
    $code = registerDevice($this)['code'];
    $this->post('/staf/pasang', ['code' => $code]);

    $this->post('/staf/pasang', ['code' => $code])->assertSessionHasErrors('code');
});

it('does not accept an expired pairing code', function () {
    $code = registerDevice($this)['code'];
    $this->travel(config('staff.pairing_minutes') + 1)->minutes();

    $this->post('/staf/pasang', ['code' => $code])->assertSessionHasErrors('code');
});

it('does not lock out the other devices on the outlet Wi-Fi after a few wrong codes', function () {
    // Every phone and tablet at the outlet shares one address: a few typos on one must not block the rest.
    $code = registerDevice($this)['code'];
    auth()->logout();
    foreach (range(1, 10) as $n) {
        $this->post('/staf/pasang', ['code' => 'SALAH'.$n.'XY'])->assertSessionHasErrors('code');
    }

    $this->post('/staf/pasang', ['code' => $code])->assertRedirect('/staf');
});

it('asks to wait a minute after many wrong codes, on the form rather than an error page', function () {
    $code = registerDevice($this)['code'];
    auth()->logout();
    foreach (range(1, 30) as $n) {
        $this->post('/staf/pasang', ['code' => 'SALAH'.$n.'XY']);
    }

    $this->from('/staf/pasang')->post('/staf/pasang', ['code' => $code])
        ->assertRedirect('/staf/pasang')
        ->assertSessionHasErrors(['code' => 'Terlalu banyak percobaan kode dari jaringan ini. Tunggu 1 menit, lalu coba lagi.']);
    expect(Device::withoutTenancy()->sole()->token_hash)->toBeNull();

    $this->travel(61)->seconds();
    $this->post('/staf/pasang', ['code' => $code])->assertRedirect('/staf');
});

it('tells a browser too old for the app instead of showing a blank page', function () {
    $this->get('/staf/pasang')->assertOk()->assertSee('Browser terlalu lama')->assertSee('Chrome versi 87');
});

it('sends an unknown device to the pairing screen', function () {
    $this->get('/staf')->assertRedirect('/staf/pasang');
    $this->withCookie(config('staff.device_cookie'), 'not-a-token')->get('/staf')->assertRedirect('/staf/pasang');
});

it('locks out a revoked device', function () {
    [$device, $token] = makeDevice($this->t);
    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf')->assertOk();

    $this->actingAs($this->t['user'])->delete("/perangkat/{$device->id}")->assertRedirect();

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf')->assertRedirect('/staf/pasang');
});

it('issues a fresh code that replaces the old device token', function () {
    [$device, $token] = makeDevice($this->t);

    $this->actingAs($this->t['user'])->post("/perangkat/{$device->id}/kode")->assertSessionHas('pairing');

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf')->assertRedirect('/staf/pasang');
});

it('lists the tenant\'s devices for back office', function () {
    makeDevice($this->t);

    $this->actingAs($this->t['user'])->get('/perangkat')->assertOk()
        ->assertInertia(fn ($page) => $page->component('devices/Index')->has('devices', 1)->where('devices.0.state', 'paired'));
});

it('registers the service station, kitchen, and bar screens', function (string $kind) {
    registerDevice($this, $kind);

    expect(Device::withoutTenancy()->sole()->kind)->toBe($kind);
})->with(['station', 'kitchen', 'bar']);

it('validates the device kind', function () {
    $this->actingAs($this->t['user'])->post('/perangkat', [
        'name' => 'X', 'kind' => 'laptop', 'outlet_id' => $this->t['outlet']->id,
    ])->assertSessionHasErrors('kind');

    expect(app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Device::count()))->toBe(0);
});
