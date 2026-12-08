<?php

use App\Models\Customer;
use App\Models\GuestOrder;
use App\Support\Phone;
use Illuminate\Support\Str;

// CRM: every QR order carries the guest's name and phone number, kept as one guest per number per tenant; the
// service station adds age group, gender, kind of guest and notes.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->forceFill(['qr_ordering' => true])->save();
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => makeMenuCategory($this->t)->id, 'name' => 'Teh', 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $this->send = fn (array $guest, ?string $ref = null) => $this->post("/m/{$this->table->qr_code}/pesan", [
        'client_ref' => $ref ?? (string) Str::uuid(),
        'guest' => $guest,
        'lines' => [['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]],
    ]);
    $this->staff = makeStaff($this->t, '2468', ['name' => 'Rina', 'role' => 'service']);
    [, $this->token] = makeDevice($this->t, 'station');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468']);
    $this->as = fn () => $this->withCookie(config('staff.device_cookie'), $this->token);
});

it('reads Indonesian mobile numbers as typed', function (string $typed, ?string $kept) {
    expect(Phone::normalize($typed))->toBe($kept);
})->with([
    ['0812-3456-7890', '6281234567890'],
    ['+62 812 3456 7890', '6281234567890'],
    ['81234567890', '6281234567890'],
    ['021 555 1234', null],
    ['0812', null],
    ['abc', null],
]);

it('refuses an order without a name or a usable phone number', function () {
    ($this->send)(['name' => '', 'phone' => '081234567890'])->assertSessionHasErrors('guest.name');
    ($this->send)(['name' => 'Budi', 'phone' => '021 5551234'])->assertSessionHasErrors('guest.phone');
    $this->post("/m/{$this->table->qr_code}/pesan", ['client_ref' => (string) Str::uuid(), 'lines' => [['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertSessionHasErrors('guest');

    expect(GuestOrder::withoutTenancy()->count())->toBe(0)->and(Customer::withoutTenancy()->count())->toBe(0);
});

it('keeps one guest per phone number, with the latest name and their yes to promotions', function () {
    ($this->send)(['name' => '  Budi   Santoso ', 'phone' => '0812-3456-7890', 'consent' => true])->assertRedirect();
    ($this->send)(['name' => 'Pak Budi', 'phone' => '+62 812 3456 7890'])->assertRedirect();

    $customer = Customer::withoutTenancy()->sole();
    expect($customer->tenant_id)->toBe($this->t['tenant']->id)
        ->and($customer->phone)->toBe('6281234567890')
        ->and($customer->name)->toBe('Pak Budi')
        ->and($customer->first_outlet_id)->toBe($this->t['outlet']->id)
        ->and($customer->marketing_consent_at)->not->toBeNull();

    $orders = GuestOrder::withoutTenancy()->orderBy('id')->get();
    expect($orders->pluck('customer_id')->unique()->all())->toBe([$customer->id])
        ->and($orders->first()->customer_name)->toBe('Budi Santoso');

    // The guest's own "no" withdraws it.
    ($this->send)(['name' => 'Pak Budi', 'phone' => '081234567890', 'consent' => false]);
    expect($customer->fresh()->marketing_consent_at)->toBeNull();
});

it('shows the guest at the service station and keeps what staff note when confirming', function () {
    ($this->send)(['name' => 'Sari', 'phone' => '081311112222']);
    $order = GuestOrder::withoutTenancy()->sole();

    ($this->as)()->get('/staf/pesanan')->assertInertia(fn ($page) => $page
        ->where('waiting.0.customer.name', 'Sari')
        ->where('waiting.0.customer.phone', '0813-1111-2222')
        ->where('waiting.0.customer.visits', 0)
        ->has('profileChoices.types'));

    ($this->as)()->post("/staf/pesanan/{$order->id}/konfirmasi", [
        'lines' => [],
        'customer' => ['age_group' => '25-34', 'gender' => 'P', 'customer_type' => 'keluarga', 'notes' => ' alergi kacang '],
    ])->assertRedirect();

    $customer = Customer::withoutTenancy()->sole();
    expect($customer->only('age_group', 'gender', 'customer_type', 'notes'))
        ->toBe(['age_group' => '25-34', 'gender' => 'P', 'customer_type' => 'keluarga', 'notes' => 'alergi kacang'])
        ->and($customer->profile_updated_by)->toBe($this->staff->id);

    // Next visit: staff see a returning guest, and can correct the details later.
    ($this->send)(['name' => 'Sari', 'phone' => '081311112222']);
    ($this->as)()->get('/staf/pesanan')->assertInertia(fn ($page) => $page->where('waiting.0.customer.visits', 1)->where('recent.0.customer.age_group', '25-34'));
    ($this->as)()->post("/staf/pesanan/{$order->id}/pelanggan", ['customer' => ['age_group' => '35-44', 'customer_type' => null]])->assertRedirect();
    expect($customer->fresh()->only('age_group', 'customer_type', 'gender'))->toBe(['age_group' => '35-44', 'customer_type' => null, 'gender' => 'P']);
});

it('refuses details outside the lists', function () {
    ($this->send)(['name' => 'Sari', 'phone' => '081311112222']);
    $order = GuestOrder::withoutTenancy()->sole();

    ($this->as)()->post("/staf/pesanan/{$order->id}/konfirmasi", ['customer' => ['age_group' => '99', 'gender' => 'X']])
        ->assertSessionHasErrors(['customer.age_group', 'customer.gender']);
    expect($order->fresh()->status)->toBe(GuestOrder::WAITING);
});
