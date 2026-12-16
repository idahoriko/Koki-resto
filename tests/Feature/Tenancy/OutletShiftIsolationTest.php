<?php

use App\Models\OutletShift;
use App\Tenancy\CurrentTenant;

// Outlet shifts belong to one tenant: back office sees only its own, even by outlet id; a staff device opens, closes
// and reads only its own outlet's shift, never another tenant's by id.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->leadA = makeStaff($this->a, '9090', ['name' => 'Budi', 'role' => 'lead']);
    $this->leadB = makeStaff($this->b, '9191', ['name' => 'Tono', 'role' => 'lead']);
    $this->shiftB = app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => OutletShift::create([
        'outlet_id' => $this->b['outlet']->id, 'open_outlet_id' => $this->b['outlet']->id, 'opened_at' => now(), 'opened_by' => $this->leadB->id,
    ]));
    [, $this->token] = makeDevice($this->a, 'tablet');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $this->leadA->id, 'pin' => '9090']);
    $this->asA = fn () => $this->withCookie(config('staff.device_cookie'), $this->token);
});

it('does not show another tenant\'s shifts in back office, even by outlet id', function () {
    $this->actingAs($this->a['user'])->get('/shift')->assertOk()->assertInertia(fn ($page) => $page->has('shifts', 0)->has('outlets', 1));
    $this->actingAs($this->a['user'])->get("/shift?outlet={$this->b['outlet']->id}")
        ->assertInertia(fn ($page) => $page->where('outlet', null)->has('shifts', 0));
    expect($this->actingAs($this->a['user'])->get('/shift/unduh')->streamedContent())->not->toContain('Tono');
    $this->actingAs($this->b['user'])->get('/shift')->assertInertia(fn ($page) => $page->has('shifts', 1));
});

it('keeps a device to its own outlet\'s shift', function () {
    ($this->asA)()->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('shift', null));
    ($this->asA)()->get("/staf/shift/{$this->shiftB->id}")->assertNotFound();

    // Another tenant's open shift does not stop this outlet from opening its own, and closing closes only this one.
    ($this->asA)()->post('/staf/shift/buka')->assertSessionHasNoErrors();
    ($this->asA)()->post('/staf/shift/tutup')->assertSessionHasNoErrors();
    expect($this->shiftB->fresh()->closed_at)->toBeNull()
        ->and(OutletShift::withoutTenancy()->where('tenant_id', $this->a['tenant']->id)->whereNotNull('closed_at')->count())->toBe(1);
});
