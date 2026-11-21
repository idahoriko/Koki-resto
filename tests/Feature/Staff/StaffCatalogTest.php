<?php

use App\Models\Submission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

// The device's outlet is OBONK SOLO (company 24). Products carry the Odoo companies that may use them
// and their cost per company, as SyncProducts copies them.
beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->staff = makeStaff($this->t, '2468');
    [, $this->token] = makeDevice($this->t);
    $this->withCookie(config('staff.device_cookie'), $this->token)
        ->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468']);

    $this->tenderloin = makeProduct($this->t, ['name' => 'Tenderloin', 'odoo_product_id' => 42, 'unit_cost' => 185000,
        'odoo_company_ids' => [24, 25], 'costs' => [24 => 190000]]);
    $this->kentang = makeProduct($this->t, ['name' => 'Kentang beku', 'odoo_product_id' => 43, 'unit_cost' => 30000,
        'odoo_company_ids' => [24, 25], 'costs' => [25 => 30000]]);
    $this->saus = makeProduct($this->t, ['name' => 'Saus BBQ Obonk', 'odoo_product_id' => 44, 'unit_cost' => 45000,
        'odoo_company_ids' => [24], 'purchasable' => false]);
    $this->baliOnly = makeProduct($this->t, ['name' => 'Bebek Bali', 'odoo_product_id' => 45, 'odoo_company_ids' => [25]]);
});

function staffGet($test, string $url)
{
    return $test->withCookie(config('staff.device_cookie'), $test->token)->get($url);
}

function staffPost($test, string $url, array $data)
{
    return $test->withCookie(config('staff.device_cookie'), $test->token)->post($url, $data);
}

it('lists only what the outlet\'s company may use, and only purchasable goods to request', function () {
    $names = fn (string $url) => collect(staffGet($this, $url)->viewData('page')['props']['products'])->pluck('name')->sort()->values()->all();

    expect($names('/staf/waste'))->toBe(['Kentang beku', 'Saus BBQ Obonk', 'Tenderloin'])
        ->and($names('/staf/hitung'))->toBe(['Kentang beku', 'Saus BBQ Obonk', 'Tenderloin'])
        ->and($names('/staf/minta'))->toBe(['Kentang beku', 'Tenderloin']);
});

it('estimates waste on screen with the outlet\'s own cost', function () {
    $products = collect(staffGet($this, '/staf/waste')->viewData('page')['props']['products'])->keyBy('name');

    expect((float) $products['Tenderloin']['unit_cost'])->toBe(190000.0)
        ->and((float) $products['Kentang beku']['unit_cost'])->toBe(30000.0);
});

it('prices waste from the outlet company\'s cost, or the shared cost when it has none', function () {
    Storage::fake('local');
    staffPost($this, '/staf/waste', ['client_ref' => 'w-1', 'product_id' => $this->tenderloin->id, 'quantity' => 2, 'reason' => 'Basi / busuk',
        'photo' => UploadedFile::fake()->image('waste.jpg')]);
    staffPost($this, '/staf/waste', ['client_ref' => 'w-2', 'product_id' => $this->kentang->id, 'quantity' => 2, 'reason' => 'Basi / busuk']);

    $value = fn (string $ref) => Submission::withoutTenancy()->where('client_ref', $ref)->sole()->payload;
    expect($value('w-1'))->toMatchArray(['unit_cost' => 190000, 'estimated_value' => 380000])
        ->and($value('w-2'))->toMatchArray(['unit_cost' => 30000, 'estimated_value' => 60000]);
});

it('prices counts and requests from the outlet company\'s cost too', function () {
    staffPost($this, '/staf/hitung', ['client_ref' => 'c-1', 'lines' => [['product_id' => $this->tenderloin->id, 'counted' => 3]]]);
    staffPost($this, '/staf/minta', ['client_ref' => 'm-1', 'lines' => [['product_id' => $this->tenderloin->id, 'quantity' => 2]],
        'needed_by' => now(config('app.display_timezone'))->addDay()->toDateString()]);

    $payload = fn (string $ref) => Submission::withoutTenancy()->where('client_ref', $ref)->sole()->payload;
    expect($payload('c-1')['lines'][0]['unit_cost'])->toEqual(190000)
        ->and($payload('m-1')['lines'][0]['estimated_value'])->toBe(380000);
});

it('refuses a product that the outlet\'s company may not use', function () {
    staffPost($this, '/staf/waste', ['client_ref' => 'w-x', 'product_id' => $this->baliOnly->id, 'quantity' => 1, 'reason' => 'Basi / busuk'])
        ->assertSessionHasErrors('product_id');
    staffPost($this, '/staf/hitung', ['client_ref' => 'c-x', 'lines' => [['product_id' => $this->baliOnly->id, 'counted' => 1]]])
        ->assertSessionHasErrors('lines.0.product_id');
    staffPost($this, '/staf/minta', ['client_ref' => 'm-x', 'lines' => [['product_id' => $this->saus->id, 'quantity' => 1]],
        'needed_by' => now(config('app.display_timezone'))->addDay()->toDateString()])
        ->assertSessionHasErrors('lines.0.product_id');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('refuses a product that is switched off', function () {
    $this->tenderloin->update(['active' => false]);

    staffPost($this, '/staf/waste', ['client_ref' => 'w-off', 'product_id' => $this->tenderloin->id, 'quantity' => 1, 'reason' => 'Basi / busuk'])
        ->assertSessionHasErrors('product_id');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});
