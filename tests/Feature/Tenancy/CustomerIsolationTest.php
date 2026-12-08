<?php

use App\Models\Customer;
use Illuminate\Support\Str;

// The same phone number at two tenants is two guests; one tenant's staff never see or change the other's guest.

it('keeps guests apart per tenant', function () {
    $a = makeTenant('Obonk');
    $b = makeTenant('Resto Lain');
    $orderB = makeGuestOrder($b, makeDiningTable($b, ['number' => 9]), [['item_id' => makeMenuItem($b, ['options' => []])->id, 'qty' => 1]]);

    $tableA = makeDiningTable($a, ['number' => 1]);
    $a['outlet']->forceFill(['qr_ordering' => true])->save();
    $this->post("/m/{$tableA->qr_code}/pesan", [
        'client_ref' => (string) Str::uuid(),
        'guest' => ['name' => 'Tamu A', 'phone' => '081200000001'],
        'lines' => [['item_id' => makeMenuItem($a, ['options' => []])->id, 'qty' => 1, 'option_ids' => []]],
    ])->assertRedirect();

    $customers = Customer::withoutTenancy()->orderBy('id')->get();
    expect($customers)->toHaveCount(2)
        ->and($customers->pluck('tenant_id')->all())->toBe([$b['tenant']->id, $a['tenant']->id])
        ->and($customers->last()->name)->toBe('Tamu A')
        ->and($customers->first()->name)->toBe('Tamu');

    $staffA = makeStaff($a, '2468');
    [, $token] = makeDevice($a, 'station');
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $staffA->id, 'pin' => '2468']);
    $this->withCookie(config('staff.device_cookie'), $token)
        ->post("/staf/pesanan/{$orderB->id}/pelanggan", ['customer' => ['age_group' => '18-24']])->assertNotFound();

    expect($customers->first()->fresh()->age_group)->toBeNull();
});

it('lists and downloads only the tenant\'s own guests in back office', function () {
    $a = makeTenant('Obonk');
    $b = makeTenant('Resto Lain');
    $a['outlet']->forceFill(['qr_ordering' => true])->save();
    makeGuestOrder($a, makeDiningTable($a, ['number' => 1]), [['item_id' => makeMenuItem($a, ['options' => []])->id, 'qty' => 1]]);
    $orderB = makeGuestOrder($b, makeDiningTable($b, ['number' => 9]), [['item_id' => makeMenuItem($b, ['options' => []])->id, 'qty' => 1]]);
    Customer::withoutTenancy()->whereKey($orderB->customer_id)->update(['name' => 'Rahasia B']);

    $this->actingAs($a['user'])->get('/pelanggan')->assertOk()
        ->assertInertia(fn ($page) => $page->where('total', 1)->has('customers.data', 1)->where('customers.data.0.name', 'Tamu'));
    $this->actingAs($a['user'])->get('/pelanggan?cari=Rahasia')->assertInertia(fn ($page) => $page->has('customers.data', 0));
    expect($this->actingAs($a['user'])->get('/pelanggan/unduh')->streamedContent())->not->toContain('Rahasia B')->toContain('6281200000001');
});
