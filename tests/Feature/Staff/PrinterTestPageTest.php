<?php

use Inertia\Testing\AssertableInertia as Assert;

// "Uji printer": a page on staff devices that tries the outlet's Bluetooth receipt printers in the browser. It stores
// nothing, but like every staff screen it needs a paired device and a signed-in staff member.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->lead = makeStaff($this->t, '2468', ['name' => 'Sari', 'role' => 'lead']);
    [, $this->phone] = makeDevice($this->t, 'phone');
});

it('shows the printer trial to signed-in staff with their outlet', function () {
    $this->withCookie(config('staff.device_cookie'), $this->phone)->post('/staf/masuk', ['staff_member_id' => $this->lead->id, 'pin' => '2468']);

    $this->withCookie(config('staff.device_cookie'), $this->phone)->get('/staf/uji-printer')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('staf/UjiPrinter')
            ->where('outlet', 'Obonk Solo')
            ->where('staff', 'Sari'));
});

it('needs a paired device and a staff sign-in', function () {
    $this->get('/staf/uji-printer')->assertRedirect('/staf/pasang');
    $this->withCookie(config('staff.device_cookie'), $this->phone)->get('/staf/uji-printer')->assertRedirect('/staf');
});
