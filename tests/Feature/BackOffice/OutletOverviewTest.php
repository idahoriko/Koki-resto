<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Outlet;
use App\Models\Submission;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

// Back office home (layout D, "Hari ini"): one card per outlet and a list of what needs attention. Days and weeks
// are WIB and follow when staff recorded an input, not when it reached the server.

beforeEach(function () {
    Queue::fake();
    // Wednesday 25 Nov 2026, 12.00 WIB.
    Carbon::setTestNow('2026-11-25 05:00:00');
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo', 'brand' => 'Obonk']);
    $this->dewi = makeStaff($this->t, '2468');
});

function overview($test, ?User $user = null)
{
    return $test->actingAs($user ?? $test->t['user'])->get('/dashboard')->assertOk();
}

/** A WIB wall-clock time, as stored (UTC). */
function wib(string $time): Carbon
{
    return Carbon::parse($time, 'Asia/Jakarta')->utc();
}

function waste(array $t, int $value, string $recordedAt, array $overrides = []): Submission
{
    return makeSubmission($t, [
        'status' => 'sent',
        'recorded_at' => wib($recordedAt),
        'payload' => ['odoo_product_id' => 42, 'product_name' => 'Tenderloin', 'uom' => 'kg', 'quantity' => 1, 'reason' => 'Basi / busuk', 'estimated_value' => $value],
        ...$overrides,
    ]);
}

/** A recorded delivery of P00034: Tenderloin 5 kg came as 3,5 kg, Kentang beku 10 kg as 12 kg, Bawang as ordered. */
function deliveryWithDifferences(array $t, string $recordedAt, array $overrides = []): Submission
{
    return makeSubmission($t, [
        'type' => 'receipt',
        'status' => 'sent',
        'recorded_at' => wib($recordedAt),
        'staff_member_id' => null,
        'payload' => [
            'picking_name' => 'WH/IN/00007', 'origin' => 'P00034', 'supplier' => 'CV Sumber Pangan', 'differences' => 2,
            'lines' => [
                ['move_id' => 70, 'product' => 'Tenderloin', 'uom' => 'kg', 'ordered' => 5, 'received' => 3.5, 'difference' => -1.5],
                ['move_id' => 71, 'product' => 'Kentang beku', 'uom' => 'kg', 'ordered' => 10, 'received' => 12, 'difference' => 2],
                ['move_id' => 72, 'product' => 'Bawang', 'uom' => 'kg', 'ordered' => 2, 'received' => 2, 'difference' => 0],
            ],
        ],
        ...$overrides,
    ]);
}

function failed(Submission $s, string $error): Submission
{
    $s->forceFill(['status' => 'failed', 'last_error' => $error])->save();

    return $s;
}

it('shows one card per outlet of the tenant, by brand then name, under today\'s date', function () {
    app(CurrentTenant::class)->run($this->t['tenant']->id, function () {
        Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali', 'brand' => 'Obonk']);
        Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Bebek Kartini', 'brand' => 'Bebek H. Slamet']);
    });

    overview($this)->assertInertia(fn ($page) => $page->component('Dashboard')
        ->where('date', 'Rabu, 25 November 2026')
        ->where('outlets.0.name', 'Bebek Kartini')
        ->where('outlets.1.name', 'Obonk Bali')
        ->where('outlets.2.name', 'Obonk Solo')
        ->where('outlets.2.brand', 'Obonk')
        ->where('canDecide', true)
        ->where('thresholds', ['photo' => 100000, 'approval' => 250000]));
});

it('adds up waste for today and this week by when it was recorded, without rejected inputs', function () {
    waste($this->t, 60000, '2026-11-25 08:00');
    waste($this->t, 25000, '2026-11-25 09:00', ['status' => 'held']);
    waste($this->t, 40000, '2026-11-24 23:30');
    waste($this->t, 999000, '2026-11-25 10:00', ['status' => 'rejected']);
    // Recorded Sunday night without signal, reached the server this morning: last week.
    waste($this->t, 70000, '2026-11-22 20:00', ['created_at' => wib('2026-11-25 07:00')]);

    overview($this)->assertInertia(fn ($page) => $page
        ->where('outlets.0.waste_today', 85000)
        ->where('outlets.0.waste_week', 125000));
});

it('tells whether the outlet counted its stock this week', function (Closure $make, string $key, string $label) {
    $make($this->t);

    overview($this)->assertInertia(fn ($page) => $page
        ->where('outlets.0.count.key', $key)
        ->where('outlets.0.count.label', $label));
})->with([
    'not yet' => [fn () => null, 'wait', 'Hitung stok belum'],
    'only last week' => [fn ($t) => makeStockCount($t, overrides: ['status' => 'sent', 'recorded_at' => wib('2026-11-20 16:00')]), 'wait', 'Hitung stok belum'],
    'rejected' => [fn ($t) => makeStockCount($t, overrides: ['status' => 'rejected', 'recorded_at' => wib('2026-11-24 16:00')]), 'wait', 'Hitung stok belum'],
    'waiting for a decision' => [fn ($t) => makeStockCount($t, overrides: ['recorded_at' => wib('2026-11-24 16:00')]), 'wait', 'Hitung stok menunggu persetujuan'],
    'on its way to Odoo' => [fn ($t) => makeStockCount($t, overrides: ['status' => 'pending', 'recorded_at' => wib('2026-11-24 16:00')]), 'wait', 'Hitung stok sedang dikirim'],
    'done on Monday' => [fn ($t) => makeStockCount($t, overrides: ['status' => 'sent', 'recorded_at' => wib('2026-11-23 16:00')]), 'ok', 'Hitung stok ✓ Senin'],
    'failed' => [fn ($t) => makeStockCount($t, overrides: ['status' => 'failed', 'recorded_at' => wib('2026-11-23 16:00')]), 'bad', 'Hitung stok gagal ke Odoo'],
]);

it('points at the largest flagged difference of an approved count', function () {
    // Odoo had 10 kg Tenderloin, 8 kg counted (−20%); Kentang beku as counted.
    makeStockCount($this->t, [42 => 10, 43 => 12.5], ['status' => 'sent', 'recorded_at' => wib('2026-11-23 16:00')]);

    overview($this)->assertInertia(fn ($page) => $page
        ->where('outlets.0.count_flag', 'Selisih Tenderloin −2 kg')
        ->where('outlets.0.alert', true));
});

it('waits for approval before pointing at a count\'s differences', function () {
    makeStockCount($this->t, [42 => 10, 43 => 12.5], ['recorded_at' => wib('2026-11-24 16:00')]);

    overview($this)->assertInertia(fn ($page) => $page->where('outlets.0.count_flag', null));
});

it('counts today\'s deliveries and the late ones', function () {
    makeExpectedReceipt($this->t, ['scheduled_at' => wib('2026-11-25 14:00')]);
    makeExpectedReceipt($this->t, ['odoo_picking_id' => 8, 'name' => 'WH/IN/00008', 'origin' => 'P00035', 'scheduled_at' => wib('2026-11-23 09:00')]);
    makeExpectedReceipt($this->t, ['odoo_picking_id' => 9, 'name' => 'WH/IN/00009', 'origin' => 'P00036', 'scheduled_at' => wib('2026-11-26 09:00')]);
    makeSubmission($this->t, ['type' => 'receipt', 'status' => 'sent', 'recorded_at' => wib('2026-11-25 09:00'), 'payload' => ['origin' => 'P00033', 'lines' => [], 'differences' => 0]]);

    overview($this)->assertInertia(fn ($page) => $page
        ->where('outlets.0.deliveries', ['done' => 1, 'due' => 3, 'late' => 1])
        ->where('outlets.0.alert', true)
        ->where('attention.0.kind', 'late')
        ->where('attention.0.outlet', 'Obonk Solo')
        ->where('attention.0.title', 'Kiriman P00035 dari CV Sumber Pangan')
        ->where('attention.0.detail', 'Dijadwalkan Senin, 23 Nov 09.00, belum diterima outlet'));
});

it('tells purchasing about deliveries that differ from the order', function () {
    deliveryWithDifferences($this->t, '2026-11-24 10:05', ['staff_member_id' => $this->dewi->id]);
    deliveryWithDifferences($this->t, '2026-11-24 11:00', ['status' => 'rejected']);
    deliveryWithDifferences($this->t, '2026-11-17 10:00');

    overview($this)->assertInertia(fn ($page) => $page
        ->has('attention', 1)
        ->where('attention.0.kind', 'difference')
        ->where('attention.0.title', 'Kiriman P00034 dari CV Sumber Pangan beda dari pesanan')
        ->where('attention.0.detail', 'Tenderloin kurang 1,5 kg · Kentang beku lebih 2 kg')
        ->where('attention.0.note', 'Sisa pesanan menjadi kiriman susulan di Odoo.')
        ->where('attention.0.when', 'Diterima Dewi, Selasa 24 Nov 10.05'));
});

it('lists inputs that failed to reach Odoo first, then those waiting for a decision', function () {
    $held = makePurchaseRequest($this->t, ['recorded_at' => wib('2026-11-25 08:00'), 'staff_member_id' => $this->dewi->id]);
    $failed = failed(waste($this->t, 60000, '2026-11-25 09:15', ['staff_member_id' => $this->dewi->id]), 'Odoo: lokasi scrap tidak ditemukan');

    overview($this)->assertInertia(fn ($page) => $page
        ->where('outlets.0.failed', 1)
        ->where('outlets.0.held', 1)
        ->where('outlets.0.alert', true)
        ->where('attention.0.kind', 'failed')
        ->where('attention.0.id', $failed->id)
        ->where('attention.0.title', 'Waste · Tenderloin 1 kg')
        ->where('attention.0.when', 'Dewi, Rabu 25 Nov 09.15')
        ->where('attention.0.error', 'Odoo: lokasi scrap tidak ditemukan')
        ->where('attention.1.kind', 'held')
        ->where('attention.1.id', $held->id)
        ->where('attention.1.title', 'Minta barang · 2 barang · untuk 16 Nov')
        ->where('attention.1.value', 1325000));
});

it('marks an outlet for attention only when something needs it', function (Closure $make, bool $alert) {
    $make($this->t);

    overview($this)->assertInertia(fn ($page) => $page->where('outlets.0.alert', $alert));
})->with([
    'nothing happened' => [fn () => null, false],
    'waste below the approval threshold' => [fn ($t) => waste($t, 250000, '2026-11-25 08:00'), false],
    'waste above it today' => [fn ($t) => waste($t, 250001, '2026-11-25 08:00'), true],
    'one input waiting' => [fn ($t) => makePurchaseRequest($t), false],
    'two inputs waiting' => [function ($t) {
        makePurchaseRequest($t);
        makePurchaseRequest($t);
    }, true],
]);

it('says when there is nothing to look at', function () {
    overview($this)->assertInertia(fn ($page) => $page
        ->where('outlets.0.held', 0)
        ->where('outlets.0.deliveries', ['done' => 0, 'due' => 0, 'late' => 0])
        ->has('attention', 0));
});

it('sends a failed input to Odoo again', function () {
    $s = failed(waste($this->t, 60000, '2026-11-25 09:15'), 'Odoo tidak menjawab');

    $this->actingAs($this->t['user'])->post("/input/{$s->id}/kirim-ulang")
        ->assertRedirect()
        ->assertSessionHas('notice', 'Dikirim ulang ke Odoo.');

    expect(Submission::withoutTenancy()->find($s->id)->status->value)->toBe('pending');
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $s->id);
});

it('does not send again an input that has not failed', function (string $status) {
    $s = waste($this->t, 60000, '2026-11-25 09:15', ['status' => $status]);

    $this->actingAs($this->t['user'])->post("/input/{$s->id}/kirim-ulang")->assertSessionHasErrors('submission');

    expect(Submission::withoutTenancy()->find($s->id)->status->value)->toBe($status);
    Queue::assertNothingPushed();
})->with(['sent', 'pending', 'held', 'rejected']);

it('shows the page to other back office roles without the buttons to act', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);
    $s = failed(waste($this->t, 60000, '2026-11-25 09:15'), 'x');

    overview($this, $viewer)->assertInertia(fn ($page) => $page->where('canDecide', false)->where('heldCount', null));
    $this->actingAs($viewer)->post("/input/{$s->id}/kirim-ulang")->assertForbidden();
    Queue::assertNothingPushed();
});

it('shows how many inputs wait for a decision next to the approvals menu', function () {
    makePurchaseRequest($this->t);
    makeStockCount($this->t);
    makeSubmission($this->t, ['status' => 'pending']);

    $this->actingAs($this->t['user'])->get('/persetujuan')->assertInertia(fn ($page) => $page->where('heldCount', 2));
});

it('opens the back office at today\'s overview', function () {
    $this->get('/')->assertRedirect('/dashboard');
});
