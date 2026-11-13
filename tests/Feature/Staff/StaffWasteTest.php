<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->staff = makeStaff($this->t, '2468');
    $this->product = makeProduct($this->t, ['name' => 'Tenderloin', 'unit_cost' => 185000]);
});

function staffOn($test, string $kind = 'phone')
{
    [$device, $token] = makeDevice($test->t, $kind);
    $test->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $test->staff->id, 'pin' => '2468']);

    return [$device, $token];
}

function saveWaste($test, string $token, array $data = [])
{
    return $test->withCookie(config('staff.device_cookie'), $token)->post('/staf/waste', [
        'client_ref' => 'hp-0001',
        'product_id' => $test->product->id,
        'quantity' => 0.3,
        'reason' => 'Basi / busuk',
        ...$data,
    ]);
}

it('shows the waste form with the tenant\'s products', function () {
    [, $token] = staffOn($this);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/waste')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/Waste')->has('products', 1)->has('reasons'));
});

it('records waste for the device outlet and staff member, priced on the server', function () {
    [$device, $token] = staffOn($this);

    saveWaste($this, $token, ['estimated_value' => 1, 'outlet_id' => 999])
        ->assertRedirect('/staf/beranda')
        ->assertSessionHas('notice', 'Waste Tenderloin 0,3 kg tercatat.');

    $s = Submission::withoutTenancy()->sole();
    expect($s->outlet_id)->toBe($device->outlet_id)
        ->and($s->staff_member_id)->toBe($this->staff->id)
        ->and($s->payload['estimated_value'])->toBe(55500)
        ->and($s->status->value)->toBe('pending');
    Queue::assertPushed(PushSubmissionToOdoo::class);
});

it('holds expensive waste for back office approval', function () {
    [, $token] = staffOn($this);

    saveWaste($this, $token, ['quantity' => 2.5])
        ->assertSessionHas('notice', fn ($n) => str_contains($n, 'menunggu persetujuan'));

    expect(Submission::withoutTenancy()->sole()->status->value)->toBe('held');
    Queue::assertNothingPushed();
});

it('stores a retried save only once', function () {
    [, $token] = staffOn($this);

    saveWaste($this, $token);
    saveWaste($this, $token);

    expect(Submission::withoutTenancy()->count())->toBe(1);
    Queue::assertPushed(PushSubmissionToOdoo::class, 1);
});

it('locks the shared tablet after each save', function () {
    [, $token] = staffOn($this, 'tablet');

    saveWaste($this, $token)->assertRedirect('/staf');

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')->assertRedirect('/staf');
});

it('validates quantity and reason', function () {
    [, $token] = staffOn($this);

    saveWaste($this, $token, ['quantity' => 0, 'reason' => 'Dimakan staf'])
        ->assertSessionHasErrors(['quantity', 'reason']);
});

it('requires a staff PIN before recording waste', function () {
    [, $token] = makeDevice($this->t);

    saveWaste($this, $token)->assertRedirect('/staf');
    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('shows today\'s inputs from this outlet on the home screen', function () {
    [, $token] = staffOn($this);
    saveWaste($this, $token);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->has('recent', 1)
            ->where('recent.0.title', 'Waste · Tenderloin 0,3 kg')
            ->where('recent.0.who', 'Dewi')
            ->where('recent.0.status.label', 'Sedang dikirim'));
});

it('uses the outlet\'s local day (WIB) for today\'s list', function () {
    [, $token] = staffOn($this);
    // 23.00 WIB on 13 Nov is 16.00 UTC; at 01.00 WIB on 14 Nov it is no longer "today".
    $this->travelTo(Carbon::parse('2026-11-13 16:00', 'UTC'));
    saveWaste($this, $token, ['client_ref' => 'late-night']);
    $this->travelTo(Carbon::parse('2026-11-13 18:00', 'UTC'));
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $this->staff->id, 'pin' => '2468']);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->has('recent', 0));
});
