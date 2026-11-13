<?php

use App\Models\Outlet;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->t = makeTenant();
    $this->staff = makeStaff($this->t, '2468');
    [$this->device, $this->token] = makeDevice($this->t);
});

function onDevice($test, ?string $token = null)
{
    return $test->withCookie(config('staff.device_cookie'), $token ?? $test->token);
}

it('lists only active staff of the device outlet', function () {
    makeStaff($this->t, '1111', ['name' => 'Rudi', 'active' => false]);
    $other = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id]));
    makeStaff($this->t, '1111', ['name' => 'Sari', 'outlet_id' => $other->id]);

    onDevice($this)->get('/staf')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/Login')
            ->has('staff', 1)
            ->where('staff.0.name', 'Dewi')
            ->missing('staff.0.pin_hash'));
});

it('signs in with the right PIN', function () {
    onDevice($this)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468'])
        ->assertRedirect('/staf/beranda');

    onDevice($this)->get('/staf/beranda')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/Home')->where('staff.name', 'Dewi'));
});

it('rejects a wrong PIN', function () {
    onDevice($this)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '0000'])
        ->assertSessionHasErrors('pin');

    onDevice($this)->get('/staf/beranda')->assertRedirect('/staf');
});

it('locks the PIN after too many wrong attempts', function () {
    foreach (range(1, config('staff.pin_attempts')) as $i) {
        onDevice($this)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '0000']);
    }

    onDevice($this)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468'])
        ->assertSessionHasErrors(['pin' => 'Terlalu banyak PIN salah. Coba lagi dalam 60 detik.']);
});

it('does not let staff of another outlet sign in on this device', function () {
    $other = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id]));
    $sari = makeStaff($this->t, '1357', ['name' => 'Sari', 'outlet_id' => $other->id]);

    onDevice($this)->post('/staf/masuk', ['staff_member_id' => $sari->id, 'pin' => '1357'])
        ->assertSessionHasErrors('staff_member_id');
});

it('asks for the PIN again after the shared tablet is idle', function () {
    [, $tablet] = makeDevice($this->t, 'tablet');
    onDevice($this, $tablet)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468']);
    onDevice($this, $tablet)->get('/staf/beranda')->assertOk();

    $this->travel(config('staff.idle_minutes.tablet') + 1)->minutes();

    onDevice($this, $tablet)->get('/staf/beranda')->assertRedirect('/staf');
});

it('does not carry a staff session over to another device', function () {
    onDevice($this)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468']);
    [, $otherToken] = makeDevice($this->t, 'tablet');

    onDevice($this, $otherToken)->get('/staf/beranda')->assertRedirect('/staf');
});

it('signs out', function () {
    onDevice($this)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468']);
    onDevice($this)->post('/staf/keluar')->assertRedirect('/staf');

    onDevice($this)->get('/staf/beranda')->assertRedirect('/staf');
});
