<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Queue::fake();
    // Sunday 15 Nov 2026, 10.00 WIB.
    $this->travelTo(Carbon::parse('2026-11-15 03:00:00', 'UTC'));
    $this->t = makeTenant();
    $this->staff = makeStaff($this->t, '2468');
    $this->tenderloin = makeProduct($this->t, ['name' => 'Tenderloin', 'odoo_product_id' => 42, 'unit_cost' => 185000]);
    $this->kentang = makeProduct($this->t, ['name' => 'Kentang beku', 'odoo_product_id' => 43, 'unit_cost' => 32000, 'category' => 'Sayur & umbi']);
});

function requestDevice($test, string $kind = 'phone'): string
{
    [, $token] = makeDevice($test->t, $kind);
    $test->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $test->staff->id, 'pin' => '2468']);

    return $token;
}

function saveRequest($test, string $token, array $data = [])
{
    return $test->withCookie(config('staff.device_cookie'), $token)->post('/staf/minta', [
        'client_ref' => 'hp-m-0001',
        'lines' => [
            ['product_id' => $test->tenderloin->id, 'quantity' => 5],
            ['product_id' => $test->kentang->id, 'quantity' => '12.5'],
        ],
        'needed_by' => '2026-11-16',
        ...$data,
    ]);
}

it('shows the products to request without costs, and the dates staff can pick', function () {
    $token = requestDevice($this);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/minta')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/PurchaseRequest')
            ->has('products', 2)
            ->has('products.0', fn (AssertableInertia $p) => $p->hasAll(['id', 'name', 'uom', 'category']))
            ->where('dates.today', '2026-11-15')
            ->where('dates.tomorrow', '2026-11-16')
            ->where('dates.max', '2026-12-15'));
});

it('holds the request for purchasing, priced on the server', function () {
    $token = requestDevice($this);

    saveRequest($this, $token, ['lines' => [
        ['product_id' => $this->tenderloin->id, 'quantity' => 5, 'unit_cost' => 1, 'odoo_product_id' => 999],
        ['product_id' => $this->kentang->id, 'quantity' => '12.5'],
    ], 'note' => 'Untuk acara Sabtu'])
        ->assertRedirect('/staf/beranda')
        ->assertSessionHas('notice', fn ($n) => str_contains($n, '2 barang') && str_contains($n, 'purchasing'))
        ->assertSessionHas('saved', 'hp-m-0001');

    $s = Submission::withoutTenancy()->sole();
    expect($s->type->value)->toBe('purchase_request')
        ->and($s->status->value)->toBe('held')
        ->and($s->staff_member_id)->toBe($this->staff->id)
        ->and($s->payload['lines'][0])->toMatchArray([
            'product_id' => $this->tenderloin->id, 'odoo_product_id' => 42, 'product_name' => 'Tenderloin',
            'uom' => 'kg', 'quantity' => 5, 'unit_cost' => 185000, 'estimated_value' => 925000,
        ])
        ->and($s->payload['lines'][1])->toMatchArray(['quantity' => 12.5, 'estimated_value' => 400000])
        ->and($s->payload['estimated_value'])->toBe(1325000)
        ->and($s->payload['needed_by'])->toBe('2026-11-16')
        ->and($s->payload['note'])->toBe('Untuk acara Sabtu')
        ->and($s->payload)->not->toHaveKey('odoo_partner_id');
    Queue::assertNotPushed(PushSubmissionToOdoo::class);
});

it('needs at least one item, each item once, and amounts above zero', function () {
    $token = requestDevice($this);

    saveRequest($this, $token, ['lines' => []])->assertSessionHasErrors('lines');
    saveRequest($this, $token, ['lines' => [
        ['product_id' => $this->kentang->id, 'quantity' => 1],
        ['product_id' => $this->kentang->id, 'quantity' => 2],
    ]])->assertSessionHasErrors('lines.1.product_id');
    saveRequest($this, $token, ['lines' => [['product_id' => $this->kentang->id, 'quantity' => 0]]])
        ->assertSessionHasErrors('lines.0.quantity');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('takes a date from today up to a month ahead, in outlet time', function () {
    $token = requestDevice($this);

    saveRequest($this, $token, ['needed_by' => '2026-11-14'])->assertSessionHasErrors('needed_by');
    saveRequest($this, $token, ['needed_by' => '2026-12-16'])->assertSessionHasErrors('needed_by');
    saveRequest($this, $token, ['needed_by' => 'besok'])->assertSessionHasErrors('needed_by');
    saveRequest($this, $token, ['needed_by' => null])->assertSessionHasErrors('needed_by');
    expect(Submission::withoutTenancy()->count())->toBe(0);

    // 01.00 WIB on the 16th: UTC still says the 15th, but at the outlet that day is over.
    $this->travelTo(Carbon::parse('2026-11-15 18:00:00', 'UTC'));
    $token = requestDevice($this);
    saveRequest($this, $token, ['needed_by' => '2026-11-15'])->assertSessionHasErrors('needed_by');
    saveRequest($this, $token, ['needed_by' => '2026-11-16'])->assertSessionHasNoErrors();
});

it('stores a retried save only once', function () {
    $token = requestDevice($this);

    saveRequest($this, $token);
    saveRequest($this, $token);

    expect(Submission::withoutTenancy()->count())->toBe(1);
});

it('locks the shared tablet after each save', function () {
    $token = requestDevice($this, 'tablet');

    saveRequest($this, $token)->assertRedirect('/staf');

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')->assertRedirect('/staf');
});

it('shows the request on the home screen as waiting for approval', function () {
    $token = requestDevice($this);
    saveRequest($this, $token);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->where('recent.0.title', 'Minta barang · 2 barang · untuk 16 Nov')
            ->where('recent.0.status.label', 'Menunggu persetujuan'));
});

it('requires a staff PIN before requesting', function () {
    [, $token] = makeDevice($this->t);

    saveRequest($this, $token)->assertRedirect('/staf');
    expect(Submission::withoutTenancy()->count())->toBe(0);
});
