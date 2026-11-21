<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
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

    saveWaste($this, $token, ['quantity' => 2.5, 'photo' => UploadedFile::fake()->image('waste.jpg')])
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

// Foto waste: wajib di atas config('odoo.waste_photo_threshold') (Rp100.000), dinilai dari biaya di server.

it('asks for a photo when the waste is worth more than the photo threshold', function () {
    [, $token] = staffOn($this);

    // 1 kg Tenderloin = Rp185.000. A low value sent by the device does not lift the rule.
    saveWaste($this, $token, ['quantity' => 1, 'estimated_value' => 1])
        ->assertSessionHasErrors('photo');
    expect(session('errors')->first('photo'))->toContain('Rp 100.000');

    expect(Submission::withoutTenancy()->count())->toBe(0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
});

it('stores the waste photo privately under the device tenant, named after the input', function () {
    [$device, $token] = staffOn($this);

    saveWaste($this, $token, ['quantity' => 1, 'photo' => UploadedFile::fake()->image('waste.jpg', 900, 1200)])
        ->assertRedirect('/staf/beranda');

    $s = Submission::withoutTenancy()->sole();
    expect($s->status->value)->toBe('pending')
        ->and($s->payload['photo_path'])->toBe("tenants/{$device->tenant_id}/waste/".hash('sha256', 'hp-0001').'.jpg');
    Storage::disk('local')->assertExists($s->payload['photo_path']);
});

it('takes a photo of cheaper waste too when staff add one', function () {
    [, $token] = staffOn($this);

    saveWaste($this, $token, ['photo' => UploadedFile::fake()->image('waste.jpg')])->assertSessionHasNoErrors();

    expect(Submission::withoutTenancy()->sole()->payload['photo_path'])->not->toBeNull();
});

it('keeps one photo file when a save is retried', function () {
    [, $token] = staffOn($this);

    saveWaste($this, $token, ['quantity' => 1, 'photo' => UploadedFile::fake()->image('waste.jpg')]);
    saveWaste($this, $token, ['quantity' => 1, 'photo' => UploadedFile::fake()->image('waste.jpg')]);

    expect(Submission::withoutTenancy()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('accepts only photos', function () {
    [, $token] = staffOn($this);

    saveWaste($this, $token, ['photo' => UploadedFile::fake()->create('waste.pdf', 20, 'application/pdf')])
        ->assertSessionHasErrors('photo');
});

it('tells the waste screen when a photo is needed', function () {
    [, $token] = staffOn($this);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/waste')
        ->assertInertia(fn ($page) => $page->where('photoThreshold', 100000)->where('photoMaxKb', config('staff.photo_max_kb')));
});
