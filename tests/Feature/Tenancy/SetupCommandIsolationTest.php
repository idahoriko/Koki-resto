<?php

use App\Models\StaffMember;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => $this->b['outlet']->update(['name' => 'Cabang Pusat']));
});

it('asks which company when there is more than one, instead of guessing', function () {
    $this->artisan('koki:staf', ['outlet' => 'Cabang Pusat', 'nama' => 'Budi'])->assertFailed();

    expect(StaffMember::withoutTenancy()->count())->toBe(0);
});

it('does not put staff into another company\'s outlet with the same name', function () {
    $this->artisan('koki:staf', ['outlet' => 'Cabang Pusat', 'nama' => 'Budi', '--tenant' => $this->a['tenant']->slug])->assertFailed();
    $this->artisan('koki:staf', ['outlet' => 'Cabang Pusat', 'nama' => 'Budi', '--tenant' => $this->b['tenant']->slug])->assertSuccessful();

    expect(StaffMember::withoutTenancy()->sole()->tenant_id)->toBe($this->b['tenant']->id);
});
