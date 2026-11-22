<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\ExpectedReceipt;
use App\Models\Submission;
use App\Submissions\StockCountDifferences;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

// Inputs that reach the server late (device queue) are placed by when they were recorded (recorded_at).
// Recorded before a count that is still held: the count waits for them and counts them once (StockCountBaseline).
// Recorded before a count that is already approved: the physical stock was counted with them, so applying them
// again would count them twice; they are held for back office with a warning.

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->t = makeTenant();
    $this->dewi = makeStaff($this->t, '2468');
    $this->product = makeProduct($this->t, ['name' => 'Tenderloin', 'unit_cost' => 185000, 'odoo_product_id' => 42, 'uom' => 'kg']);
    Carbon::setTestNow('2026-11-23 03:00:00');
    [, $this->token] = makeDevice($this->t);
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $this->dewi->id, 'pin' => '2468']);
    $this->pass = session('staff.pass');
});

/** A count of Tenderloin recorded at $at (UTC) with Odoo read 5 seconds later. */
function countRecordedAt(array $t, string $at, string $status, float $counted = 1, float $snapshot = 9.8): Submission
{
    $payload = ['lines' => [['product_id' => 1, 'odoo_product_id' => 42, 'product_name' => 'Tenderloin', 'uom' => 'kg', 'unit_cost' => 185000, 'counted' => $counted]], 'note' => null];
    $payload = [...StockCountDifferences::withSystem($payload, [42 => $snapshot], Carbon::parse($at)->addSeconds(5)), 'snapshot_sent_ids' => []];
    $s = makeSubmission($t, ['type' => 'stock_count', 'status' => $status, 'payload' => $payload]);
    $s->forceFill(['created_at' => Carbon::parse($at), 'recorded_at' => Carbon::parse($at)])->save();

    return $s;
}

/** Waste of 1,2 kg Tenderloin (Rp222.000: photo needed, below the approval limit) from the device queue, recorded $age seconds before it arrives. */
function lateWaste($test, int $age, string $ref = 'hp-late-1')
{
    $response = $test->withCookie(config('staff.device_cookie'), $test->token)
        ->withHeaders(['Accept' => 'application/json', 'X-Staff-Pass' => $test->pass])
        ->post('/staf/waste', [
            'client_ref' => $ref, 'product_id' => $test->product->id, 'quantity' => 1.2, 'reason' => 'Basi / busuk',
            'photo' => UploadedFile::fake()->image('waste.jpg'), 'age_seconds' => $age,
        ]);
    $test->flushHeaders();

    return $response;
}

it('holds waste that arrives late but was recorded before an approved count', function () {
    countRecordedAt($this->t, '2026-11-23 03:20:00', 'pending');
    $this->travelTo(Carbon::parse('2026-11-23 04:00:00'));

    lateWaste($this, 3000)->assertCreated()->assertJson(['status' => 'held']);

    $waste = Submission::withoutTenancy()->where('type', 'waste')->sole();
    expect($waste->status->value)->toBe('held')
        ->and($waste->payload['before_count'])->toContain('Hitung stok 1 barang');
    Queue::assertNotPushed(PushSubmissionToOdoo::class);
});

it('holds it whatever happened to the approved count since', function (string $status) {
    countRecordedAt($this->t, '2026-11-23 03:20:00', $status);
    $this->travelTo(Carbon::parse('2026-11-23 04:00:00'));

    lateWaste($this, 3000)->assertJson(['status' => 'held']);
})->with(['sending', 'sent', 'failed']);

it('leaves late waste recorded after the approved count alone', function () {
    countRecordedAt($this->t, '2026-11-23 03:20:00', 'sent');
    $this->travelTo(Carbon::parse('2026-11-23 04:00:00'));

    lateWaste($this, 600)->assertJson(['status' => 'pending']);
});

it('does not hold waste for a count that was rejected or is still waiting', function (string $status) {
    countRecordedAt($this->t, '2026-11-23 03:20:00', $status);
    $this->travelTo(Carbon::parse('2026-11-23 04:00:00'));

    lateWaste($this, 3000)->assertJson(['status' => 'pending']);
})->with(['rejected', 'held']);

it('makes a held count wait for late waste recorded before it, then takes it off once', function () {
    $count = countRecordedAt($this->t, '2026-11-23 03:20:00', 'held');
    $this->travelTo(Carbon::parse('2026-11-23 04:00:00'));
    lateWaste($this, 3000)->assertJson(['status' => 'pending']);

    $this->actingAs($this->t['user'])->post("/persetujuan/{$count->id}/setujui")->assertSessionHasErrors('submission');
    expect(session('errors')->first('submission'))->toContain('Waste Tenderloin 1,2 kg');

    Submission::withoutTenancy()->where('type', 'waste')->update(['status' => 'sent', 'sent_at' => Carbon::parse('2026-11-23 04:05:00')]);
    $this->actingAs($this->t['user'])->post("/persetujuan/{$count->id}/setujui")->assertSessionHasNoErrors();

    expect(Submission::withoutTenancy()->find($count->id)->payload['lines'][0])
        ->toMatchArray(['snapshot_qty' => 9.8, 'system_qty' => 8.6, 'difference' => -7.6]);
});

it('shows back office when a late input was recorded and why it is held', function () {
    countRecordedAt($this->t, '2026-11-23 03:20:00', 'sent');
    $this->travelTo(Carbon::parse('2026-11-23 04:00:00'));
    lateWaste($this, 3000);

    // 03.10 and 04.00 UTC are 10.10 and 11.00 WIB.
    $this->actingAs($this->t['user'])->get('/persetujuan')
        ->assertInertia(fn ($page) => $page->where('items.0.type', 'waste')
            ->where('items.0.at', '23 Nov, 10.10')
            ->where('items.0.arrived', '23 Nov, 11.00')
            ->where('items.0.before_count', fn ($w) => str_contains($w, 'Hitung stok 1 barang')));
});

it('gives the delivery back when back office rejects a late receipt held for a count', function () {
    $receipt = makeExpectedReceipt($this->t);
    countRecordedAt($this->t, '2026-11-23 03:20:00', 'sent');
    $this->travelTo(Carbon::parse('2026-11-23 04:00:00'));

    $this->withCookie(config('staff.device_cookie'), $this->token)
        ->withHeaders(['Accept' => 'application/json', 'X-Staff-Pass' => $this->pass])
        ->post("/staf/terima/{$receipt->id}", [
            'client_ref' => 'hp-r-late', 'lines' => [['move_id' => 70, 'received' => 5], ['move_id' => 71, 'received' => 10]],
            'photo' => UploadedFile::fake()->image('nota.jpg'), 'age_seconds' => 3000,
        ])->assertJson(['status' => 'held']);
    $this->flushHeaders();

    $held = Submission::withoutTenancy()->where('type', 'receipt')->sole();
    $this->actingAs($this->t['user'])->post("/persetujuan/{$held->id}/tolak", ['note' => 'Sudah terhitung di hitung stok'])->assertSessionHasNoErrors();

    expect(ExpectedReceipt::withoutTenancy()->find($receipt->id)->submission_id)->toBeNull();
});

it('lists the time an input was recorded on the staff home screen', function () {
    $this->travelTo(Carbon::parse('2026-11-23 04:00:00'));
    lateWaste($this, 3000);

    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/beranda')
        ->assertInertia(fn ($page) => $page->where('recent.0.at', '10.10'));
});
