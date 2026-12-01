<?php

use App\Console\Commands\KokiSiapkan;
use App\Models\Outlet;
use App\Models\StaffMember;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

it('sets up PT Koki with its outlets and a first admin with a one-time random password', function () {
    expect(Artisan::call('koki:siapkan', ['--email' => 'admin@obonksteak.id', '--nama' => 'Rina']))->toBe(0);
    preg_match('/Password sementara: (\S+)/', Artisan::output(), $m);

    $tenant = Tenant::where('slug', 'pt-koki')->sole();
    $outlets = app(CurrentTenant::class)->run($tenant->id, fn () => Outlet::orderBy('name')->pluck('name')->all());
    expect($outlets)->toHaveCount(count(KokiSiapkan::OUTLETS))
        ->toContain('Obonk Solo')->toContain('Bebek H. Slamet Kartini');

    $user = User::where('email', 'admin@obonksteak.id')->sole();
    expect($user->tenant_id)->toBe($tenant->id)
        ->and($user->role)->toBe('admin')
        ->and($user->name)->toBe('Rina')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(strlen($m[1] ?? ''))->toBeGreaterThanOrEqual(16)
        ->and(Hash::check($m[1], $user->password))->toBeTrue();

    $this->post('/login', ['email' => 'admin@obonksteak.id', 'password' => $m[1]])->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('can be run again without duplicating anything or changing the password', function () {
    $this->artisan('koki:siapkan', ['--email' => 'admin@obonksteak.id']);
    $hash = User::where('email', 'admin@obonksteak.id')->value('password');

    $this->artisan('koki:siapkan', ['--email' => 'admin@obonksteak.id'])
        ->expectsOutputToContain('sudah ada')
        ->doesntExpectOutputToContain('Password sementara')
        ->assertSuccessful();

    expect(Tenant::count())->toBe(1)
        ->and(Outlet::withoutTenancy()->count())->toBe(count(KokiSiapkan::OUTLETS))
        ->and(User::where('email', 'admin@obonksteak.id')->value('password'))->toBe($hash);
});

it('adds another back office user to the same company', function () {
    $this->artisan('koki:siapkan', ['--email' => 'admin@obonksteak.id']);

    $this->artisan('koki:siapkan', ['--email' => 'purchasing@obonksteak.id', '--peran' => 'back_office'])->assertSuccessful();

    expect(User::where('email', 'purchasing@obonksteak.id')->sole()->only(['role', 'tenant_id']))
        ->toBe(['role' => 'back_office', 'tenant_id' => Tenant::sole()->id]);
});

it('refuses an unknown role or a missing email', function () {
    $this->artisan('koki:siapkan', ['--email' => 'a@b.id', '--peran' => 'superuser'])->assertFailed();
    $this->artisan('koki:siapkan')->assertFailed();

    expect(User::count())->toBe(0);
});

it('adds a staff member to an outlet with a random PIN that works on a device', function () {
    $this->artisan('koki:siapkan', ['--email' => 'admin@obonksteak.id']);

    expect(Artisan::call('koki:staf', ['outlet' => 'obonk solo', 'nama' => 'Dewi', '--peran' => 'kitchen']))->toBe(0);
    preg_match('/PIN: (\d{4})\b/', Artisan::output(), $m);

    $staff = StaffMember::withoutTenancy()->where('name', 'Dewi')->sole();
    expect($staff->role)->toBe('kitchen')
        ->and($staff->active)->toBeTrue()
        ->and(Outlet::withoutTenancy()->find($staff->outlet_id)->name)->toBe('Obonk Solo')
        ->and($m[1] ?? null)->not->toBeNull()
        ->and(Hash::check($m[1], $staff->pin_hash))->toBeTrue()
        ->and($staff->pin_changed_at)->not->toBeNull();
});

it('gives an existing staff member a new PIN only when asked', function () {
    $this->artisan('koki:siapkan', ['--email' => 'admin@obonksteak.id']);
    $this->artisan('koki:staf', ['outlet' => 'Obonk Solo', 'nama' => 'Dewi']);
    $first = StaffMember::withoutTenancy()->where('name', 'Dewi')->value('pin_hash');

    $this->artisan('koki:staf', ['outlet' => 'Obonk Solo', 'nama' => 'Dewi'])->expectsOutputToContain('sudah ada')->assertSuccessful();
    expect(StaffMember::withoutTenancy()->where('name', 'Dewi')->value('pin_hash'))->toBe($first);

    $this->artisan('koki:staf', ['outlet' => 'Obonk Solo', 'nama' => 'Dewi', '--pin-baru' => true])->expectsOutputToContain('PIN')->assertSuccessful();
    expect(StaffMember::withoutTenancy()->where('name', 'Dewi')->value('pin_hash'))->not->toBe($first)
        ->and(StaffMember::withoutTenancy()->count())->toBe(1);
});

it('refuses an outlet that does not exist or a role staff screens do not know', function () {
    $this->artisan('koki:siapkan', ['--email' => 'admin@obonksteak.id']);

    $this->artisan('koki:staf', ['outlet' => 'Obonk Batam', 'nama' => 'Budi'])->assertFailed();
    $this->artisan('koki:staf', ['outlet' => 'Obonk Solo', 'nama' => 'Budi', '--peran' => 'kasir'])->assertFailed();

    expect(StaffMember::withoutTenancy()->count())->toBe(0);
});
