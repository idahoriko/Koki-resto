<?php

use App\Models\StaffMember;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->staffB = makeStaff($this->b, '2468', ['name' => 'Rina']);
});

it('does not list another tenant\'s staff or outlets', function () {
    makeStaff($this->a);

    $this->actingAs($this->a['user'])->get('/staf-outlet')
        ->assertInertia(fn ($page) => $page->has('staff', 1)->where('staff.0.name', 'Dewi')->has('outlets', 1));
});

it('cannot change, turn off, or re-PIN another tenant\'s staff', function () {
    $this->actingAs($this->a['user'])->post("/staf-outlet/{$this->staffB->id}/pin")->assertNotFound();
    $this->actingAs($this->a['user'])->put("/staf-outlet/{$this->staffB->id}", [
        'name' => 'X', 'role' => 'kitchen', 'outlet_id' => $this->a['outlet']->id, 'active' => false,
    ])->assertNotFound();

    $rina = StaffMember::withoutTenancy()->find($this->staffB->id);
    expect($rina->name)->toBe('Rina')
        ->and($rina->active)->toBeTrue()
        ->and(Hash::check('2468', $rina->pin_hash))->toBeTrue();
});

it('cannot add staff to, or move staff into, another tenant\'s outlet', function () {
    $dewi = makeStaff($this->a);

    $this->actingAs($this->a['user'])->post('/staf-outlet', ['name' => 'Budi', 'role' => 'kitchen', 'outlet_id' => $this->b['outlet']->id])
        ->assertSessionHasErrors('outlet_id');
    $this->actingAs($this->a['user'])->put("/staf-outlet/{$dewi->id}", ['name' => 'Dewi', 'role' => 'kitchen', 'outlet_id' => $this->b['outlet']->id, 'active' => true])
        ->assertSessionHasErrors('outlet_id');

    expect(StaffMember::withoutTenancy()->where('tenant_id', $this->b['tenant']->id)->count())->toBe(1)
        ->and(StaffMember::withoutTenancy()->find($dewi->id)->outlet_id)->toBe($this->a['outlet']->id);
});

it('does not treat a name at another tenant\'s outlet as taken', function () {
    $this->actingAs($this->a['user'])->post('/staf-outlet', ['name' => 'Rina', 'role' => 'kitchen', 'outlet_id' => $this->a['outlet']->id])
        ->assertSessionHasNoErrors();

    expect(StaffMember::withoutTenancy()->where('name', 'Rina')->count())->toBe(2);
});
