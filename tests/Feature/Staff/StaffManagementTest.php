<?php

use App\Models\Outlet;
use App\Models\StaffMember;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;

// Back office keeps the staff list and PINs (/staf-outlet), instead of php artisan koki:staf on the server.

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->solo = $this->t['outlet'];
    $this->bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali']));
    $this->dewi = makeStaff($this->t, '2468');
});

function backOffice($test, ?User $user = null)
{
    return $test->actingAs($user ?? $test->t['user']);
}

/** Signs Dewi in on a phone of her outlet and returns the device token. */
function dewiSignedIn($test): string
{
    [, $token] = makeDevice($test->t);
    $test->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $test->dewi->id, 'pin' => '2468'])
        ->assertRedirect('/staf/beranda');

    return $token;
}

function staffHome($test, string $token)
{
    return $test->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda');
}

function freshStaff(StaffMember $s): StaffMember
{
    return StaffMember::withoutTenancy()->find($s->id);
}

it('lists the staff of every outlet without their PIN', function () {
    makeStaff($this->t, '1111', ['name' => 'Andi', 'role' => 'warehouse', 'outlet_id' => $this->bali->id]);

    backOffice($this)->get('/staf-outlet')->assertOk()
        ->assertInertia(fn ($page) => $page->component('outlet-staff/Index')
            ->has('outlets', 2)
            ->has('roles', 5)
            ->has('staff', 2)
            ->where('staff.0.name', 'Andi')
            ->where('staff.0.outlet', 'Obonk Bali')
            ->where('staff.0.role', 'warehouse')
            ->where('staff.0.active', true)
            ->missing('staff.0.pin_hash')
            ->missing('staff.0.pin'));
});

it('adds a staff member with a random PIN shown once', function () {
    $response = backOffice($this)->post('/staf-outlet', ['name' => ' Budi ', 'role' => 'lead', 'outlet_id' => $this->bali->id])
        ->assertRedirect('/staf-outlet');

    $pin = session('pin');
    $budi = StaffMember::withoutTenancy()->where('name', 'Budi')->sole();
    expect($pin)->toMatchArray(['staff' => 'Budi', 'outlet' => 'Obonk Bali'])
        ->and($pin['pin'])->toMatch('/^\d{4}$/')
        ->and(Hash::check($pin['pin'], $budi->pin_hash))->toBeTrue()
        ->and($budi)->toMatchArray(['role' => 'lead', 'outlet_id' => $this->bali->id, 'active' => true, 'tenant_id' => $this->t['tenant']->id])
        ->and($budi->pin_changed_at)->not->toBeNull();

    // Flashed for one page only.
    backOffice($this)->get('/staf-outlet')->assertInertia(fn ($page) => $page->where('flash.pin.pin', $pin['pin']));
    backOffice($this)->get('/staf-outlet')->assertInertia(fn ($page) => $page->where('flash.pin', null));
});

it('checks the name, role and outlet of a new staff member', function () {
    backOffice($this)->post('/staf-outlet', ['name' => '', 'role' => 'kasir', 'outlet_id' => 999])
        ->assertSessionHasErrors(['name', 'role', 'outlet_id']);

    expect(StaffMember::withoutTenancy()->count())->toBe(1);
});

it('keeps names apart within one outlet, as staff pick their name on the shared tablet', function () {
    backOffice($this)->post('/staf-outlet', ['name' => 'dewi', 'role' => 'kitchen', 'outlet_id' => $this->solo->id])
        ->assertSessionHasErrors('name');
    backOffice($this)->post('/staf-outlet', ['name' => 'Dewi', 'role' => 'kitchen', 'outlet_id' => $this->bali->id])
        ->assertSessionHasNoErrors();

    expect(StaffMember::withoutTenancy()->where('name', 'Dewi')->count())->toBe(2);
});

it('gives a new PIN that replaces the old one and signs the staff member out of every device', function () {
    $token = dewiSignedIn($this);

    $this->travel(1)->seconds();
    backOffice($this)->post("/staf-outlet/{$this->dewi->id}/pin")->assertRedirect();

    $pin = session('pin')['pin'];
    expect(Hash::check($pin, freshStaff($this->dewi)->pin_hash))->toBeTrue()
        ->and(Hash::check('2468', freshStaff($this->dewi)->pin_hash))->toBeFalse();
    staffHome($this, $token)->assertRedirect('/staf');
});

it('keeps other staff signed in when someone else gets a new PIN', function () {
    $token = dewiSignedIn($this);
    $andi = makeStaff($this->t, '1111', ['name' => 'Andi']);

    $this->travel(1)->seconds();
    backOffice($this)->post("/staf-outlet/{$andi->id}/pin");

    staffHome($this, $token)->assertOk();
});

it('signs a new PIN out of a kitchen screen kept on for the shift, at its next refresh', function () {
    [, $token] = makeDevice($this->t, 'kitchen');
    $this->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $this->dewi->id, 'pin' => '2468'])
        ->assertRedirect('/staf/layar/dapur');
    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/layar/dapur')->assertOk();

    $this->travel(1)->seconds();
    backOffice($this)->post("/staf-outlet/{$this->dewi->id}/pin");

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/layar/dapur')->assertRedirect('/staf');
});

it('voids the staff pass of inputs kept on a device once the PIN is new', function () {
    $token = dewiSignedIn($this);
    $pass = session('staff.pass');

    $this->travel(1)->seconds();
    backOffice($this)->post("/staf-outlet/{$this->dewi->id}/pin");

    $this->withCookie(config('staff.device_cookie'), $token)
        ->withHeaders(['Accept' => 'application/json', 'X-Staff-Pass' => $pass])
        ->post('/staf/waste')
        ->assertStatus(401)
        ->assertJsonPath('message', 'Kartu staf tidak berlaku lagi. Masuk ulang dengan PIN, lalu catat ulang bila perlu.');
});

it('changes the name, role and outlet of a staff member', function () {
    backOffice($this)->put("/staf-outlet/{$this->dewi->id}", ['name' => 'Dewi Lestari', 'role' => 'lead', 'outlet_id' => $this->bali->id, 'active' => true])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(freshStaff($this->dewi))->toMatchArray(['name' => 'Dewi Lestari', 'role' => 'lead', 'outlet_id' => $this->bali->id])
        ->and(Hash::check('2468', freshStaff($this->dewi)->pin_hash))->toBeTrue();
});

it('allows saving a staff member under the name they already have', function () {
    backOffice($this)->put("/staf-outlet/{$this->dewi->id}", ['name' => 'Dewi', 'role' => 'bar', 'outlet_id' => $this->solo->id, 'active' => true])
        ->assertSessionHasNoErrors();

    expect(freshStaff($this->dewi)->role)->toBe('bar');
});

it('turns a staff member off: no sign-in, and signed out where they are signed in', function () {
    $token = dewiSignedIn($this);

    backOffice($this)->put("/staf-outlet/{$this->dewi->id}", ['name' => 'Dewi', 'role' => 'kitchen', 'outlet_id' => $this->solo->id, 'active' => false])
        ->assertSessionHasNoErrors();

    expect(freshStaff($this->dewi)->active)->toBeFalse();
    staffHome($this, $token)->assertRedirect('/staf');
    $this->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $this->dewi->id, 'pin' => '2468'])
        ->assertSessionHasErrors('staff_member_id');

    // And back on.
    backOffice($this)->put("/staf-outlet/{$this->dewi->id}", ['name' => 'Dewi', 'role' => 'kitchen', 'outlet_id' => $this->solo->id, 'active' => true]);
    expect(freshStaff($this->dewi)->active)->toBeTrue();
});

it('lets only back office manage staff and devices', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    backOffice($this, $viewer)->get('/staf-outlet')->assertForbidden();
    backOffice($this, $viewer)->post('/staf-outlet', ['name' => 'Budi', 'role' => 'kitchen', 'outlet_id' => $this->solo->id])->assertForbidden();
    backOffice($this, $viewer)->post("/staf-outlet/{$this->dewi->id}/pin")->assertForbidden();
    backOffice($this, $viewer)->put("/staf-outlet/{$this->dewi->id}", ['name' => 'X', 'role' => 'kitchen', 'outlet_id' => $this->solo->id, 'active' => false])->assertForbidden();
    backOffice($this, $viewer)->get('/perangkat')->assertForbidden();
    backOffice($this, $viewer)->post('/perangkat', ['name' => 'Tablet', 'kind' => 'tablet', 'outlet_id' => $this->solo->id])->assertForbidden();

    expect(StaffMember::withoutTenancy()->count())->toBe(1)
        ->and(freshStaff($this->dewi)->active)->toBeTrue();
});
