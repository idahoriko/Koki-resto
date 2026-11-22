<?php

use App\Models\Device;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Staff\StaffPass;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

// Mode offline, fase 1: Catat waste dan Terima barang go through a queue on the device (resources/js/lib/outbox.ts).
// A queued input carries the staff pass issued at PIN sign-in, so it is recorded for whoever recorded it even when
// it reaches the server hours later, after the tablet locked or someone else signed in.

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->t = makeTenant();
    $this->dewi = makeStaff($this->t, '2468');
    $this->andi = makeStaff($this->t, '1357', ['name' => 'Andi']);
    $this->product = makeProduct($this->t, ['name' => 'Tenderloin', 'unit_cost' => 185000]);
    Carbon::setTestNow('2026-11-23 03:00:00');
});

/** Signs a staff member in on a device and returns [device token, staff pass]. */
function signedIn($test, StaffMember $staff, string $pin, ?string $token = null, string $kind = 'phone'): array
{
    $token ??= makeDevice($test->t, $kind)[1];
    $test->withCookie(config('staff.device_cookie'), $token)
        ->post('/staf/masuk', ['staff_member_id' => $staff->id, 'pin' => $pin])
        ->assertRedirect('/staf/beranda');

    return [$token, session('staff.pass')];
}

/** A save as the device queue sends it. Headers are dropped afterwards so later page visits are plain again. */
function queued($test, string $token, ?string $pass, array $data = [], array $headers = [], string $url = '/staf/waste')
{
    $response = $test->withCookie(config('staff.device_cookie'), $token)
        ->withHeaders(array_filter(['Accept' => 'application/json', 'X-Staff-Pass' => $pass, ...$headers]))
        ->post($url, [
            'client_ref' => 'hp-0001',
            'product_id' => $test->product->id,
            'quantity' => 0.3,
            'reason' => 'Basi / busuk',
            ...$data,
        ]);
    $test->flushHeaders();

    return $response;
}

it('issues a staff pass at sign-in and gives it to the staff pages', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    expect($pass)->toBeString()->not->toBeEmpty();
    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/waste')
        ->assertInertia(fn ($page) => $page->where('staffPass', $pass));
});

it('saves waste from the device queue and answers in JSON', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    queued($this, $token, $pass)->assertCreated()
        ->assertJson(['client_ref' => 'hp-0001', 'status' => 'pending', 'locked' => false]);

    $s = Submission::withoutTenancy()->sole();
    expect($s->staff_member_id)->toBe($this->dewi->id)
        ->and($s->recorded_at->equalTo(now()))->toBeTrue();
});

it('stores the photo of queued waste', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    queued($this, $token, $pass, ['quantity' => 1, 'photo' => UploadedFile::fake()->image('waste.jpg')])->assertCreated();

    Storage::disk('local')->assertExists(Submission::withoutTenancy()->sole()->payload['photo_path']);
});

it('answers a resend of the same input with the first save', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    queued($this, $token, $pass)->assertCreated();
    queued($this, $token, $pass)->assertOk()->assertJson(['client_ref' => 'hp-0001']);

    expect(Submission::withoutTenancy()->count())->toBe(1);
});

it('dates the input when it was recorded on the device, not when it arrived', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    // Recorded 30 minutes after sign-in, in the cold store; the phone found signal 90 minutes later.
    $this->travel(2)->hours();
    queued($this, $token, $pass, ['age_seconds' => 5400])->assertCreated();

    $s = Submission::withoutTenancy()->sole();
    expect($s->recorded_at->equalTo(Carbon::parse('2026-11-23 03:30:00')))->toBeTrue()
        ->and($s->created_at->equalTo(Carbon::parse('2026-11-23 05:00:00')))->toBeTrue();
});

it('never dates an input before the staff member signed in', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    $this->travel(10)->minutes();
    queued($this, $token, $pass, ['age_seconds' => 3600])->assertCreated();

    expect(Submission::withoutTenancy()->sole()->recorded_at->equalTo(Carbon::parse('2026-11-23 03:00:00')))->toBeTrue();
});

it('refuses an age that is not a whole number of seconds from now backwards', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    queued($this, $token, $pass, ['age_seconds' => -5])->assertUnprocessable()->assertJsonValidationErrors('age_seconds');
});

it('records a queued input for the person who recorded it, not whoever is signed in now', function () {
    [$token, $passDewi] = signedIn($this, $this->dewi, '2468', kind: 'tablet');
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/keluar');
    signedIn($this, $this->andi, '1357', $token);

    queued($this, $token, $passDewi, ['age_seconds' => 120])->assertCreated()->assertJson(['locked' => false]);

    expect(Submission::withoutTenancy()->sole()->staff_member_id)->toBe($this->dewi->id);
    // Andi is still signed in: Dewi's late input did not lock the tablet on him.
    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')->assertOk()
        ->assertInertia(fn ($page) => $page->where('staff.name', 'Andi'));
});

it('locks the shared tablet after a save by the person signed in on it', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468', kind: 'tablet');

    queued($this, $token, $pass, headers: ['X-Outbox-Now' => '1'])->assertCreated()->assertJson(['locked' => true]);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')->assertRedirect('/staf');
});

it('shows the saved notice only for a save the staff member is waiting for', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    queued($this, $token, $pass, ['client_ref' => 'hp-0002'])->assertSessionMissing('notice');
    queued($this, $token, $pass, headers: ['X-Outbox-Now' => '1'])->assertSessionHas('notice', 'Waste Tenderloin 0,3 kg tercatat.');
});

it('answers validation errors in JSON', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    queued($this, $token, $pass, ['reason' => 'Dimakan staf'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('refuses a pass that no longer holds', function (Closure $spoil) {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');

    $spoiled = $spoil($this, $pass);
    $pass = is_string($spoiled) ? $spoiled : $pass;

    queued($this, $token, $pass)->assertUnauthorized()->assertJsonStructure(['message']);
    expect(Submission::withoutTenancy()->count())->toBe(0);
})->with([
    'older than the pass lifetime' => [fn ($test) => $test->travel(config('staff.pass_hours') * 60 + 1)->minutes()],
    'PIN changed since' => [fn ($test) => StaffMember::withoutTenancy()->whereKey($test->dewi->id)->update(['pin_hash' => bcrypt('9999')])],
    'staff member turned off' => [fn ($test) => StaffMember::withoutTenancy()->whereKey($test->dewi->id)->update(['active' => false])],
    'device revoked' => [fn ($test) => Device::withoutTenancy()->update(['revoked_at' => now()])],
    'tampered with' => [fn ($test, $pass) => substr($pass, 0, -2).'00'],
]);

it('uses the pass only to save, never to open staff pages', function () {
    [$token, $pass] = signedIn($this, $this->dewi, '2468');
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/keluar');

    $this->withCookie(config('staff.device_cookie'), $token)->withHeaders(['X-Staff-Pass' => $pass])
        ->get('/staf/beranda')->assertRedirect('/staf');
});

it('saves a delivery from the device queue', function () {
    $receipt = makeExpectedReceipt($this->t);
    [$token, $pass] = signedIn($this, $this->dewi, '2468');
    $this->travel(5)->minutes();

    queued($this, $token, $pass, [
        'client_ref' => 'hp-r-0001',
        'lines' => [['move_id' => 70, 'received' => 5], ['move_id' => 71, 'received' => 10]],
        'photo' => UploadedFile::fake()->image('surat-jalan.jpg'),
        'age_seconds' => 60,
    ], url: "/staf/terima/{$receipt->id}")->assertCreated()->assertJson(['client_ref' => 'hp-r-0001', 'status' => 'pending']);

    $s = Submission::withoutTenancy()->sole();
    expect($s->type->value)->toBe('receipt')
        ->and($s->staff_member_id)->toBe($this->dewi->id)
        ->and($s->recorded_at->equalTo(now()->subMinute()))->toBeTrue();
});

it('gives a pass to a staff member signed in before passes existed', function () {
    [$token] = signedIn($this, $this->dewi, '2468');
    $this->withSession(['staff' => array_diff_key(session('staff'), ['pass' => 1])]);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->where('staffPass', fn ($p) => is_string($p) && $p !== ''));
});

it('tells a device without a cookie to pair, in JSON', function () {
    $this->withHeaders(['Accept' => 'application/json'])->post('/staf/waste', [])->assertUnauthorized();
});

it('refreshes the session for a device that kept inputs past the session lifetime', function () {
    $this->get('/staf/sinyal')->assertNoContent()->assertCookie('XSRF-TOKEN');
});

it('verifies a pass only for the device it was issued on', function () {
    [$device] = makeDevice($this->t);
    [$other] = makeDevice($this->t, 'tablet');
    $pass = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => StaffPass::issue($device, $this->dewi));

    app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($pass, $device, $other) {
        expect(StaffPass::verify($pass, $device)['staff']->id)->toBe($this->dewi->id)
            ->and(StaffPass::verify($pass, $other))->toBeNull()
            ->and(StaffPass::verify('rubbish', $device))->toBeNull()
            ->and(StaffPass::verify(null, $device))->toBeNull();
    });
});
