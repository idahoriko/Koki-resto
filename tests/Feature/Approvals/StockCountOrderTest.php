<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Jobs\SnapshotStockCount;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Submissions\StockCountDifferences;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

// The pilot at Obonk Solo (21 Nov 2026): 1,4 kg of waste was recorded at 12.53 and held for approval,
// the count at 12.54 found 1 kg while Odoo still said 9,8 kg, and both were approved at 13.50.
// Applying both as they stood took the waste off twice and left -0,4 kg instead of 1 kg.

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->staff = makeStaff($this->t);
});

/** A stock input at the outlet with its own times, as if it had gone through the app. */
function stockInput(array $t, string $type, string $created, string $status, ?string $sent = null, array $payload = [], array $attrs = []): Submission
{
    $payload = $payload ?: match ($type) {
        'waste' => ['product_id' => 1, 'odoo_product_id' => 42, 'product_name' => 'Tenderloin', 'uom' => 'kg', 'quantity' => 1.4,
            'unit_cost' => 185000, 'estimated_value' => 259000, 'reason' => 'Basi / busuk'],
        'receipt' => ['odoo_picking_id' => 7, 'picking_name' => 'OSOLO/IN/00009', 'origin' => 'P00009', 'differences' => 0,
            'lines' => [['move_id' => 70, 'product_id' => 42, 'product' => 'Tenderloin', 'uom' => 'kg', 'ordered' => 2, 'received' => 2, 'difference' => 0]]],
    };
    $s = makeSubmission($t, ['type' => $type, 'status' => $status, 'payload' => $payload, ...$attrs]);
    $s->forceFill(['created_at' => Carbon::parse($created, 'UTC'), 'recorded_at' => Carbon::parse($created, 'UTC'), 'sent_at' => $sent ? Carbon::parse($sent, 'UTC') : null])->save();

    return $s;
}

/** A held count of Tenderloin (Odoo product 42) with the Odoo stock read at $snapshotAt. */
function countAt(array $t, string $created, float $counted, float $snapshotQty, string $snapshotAt, array $sentIds = [], string $status = 'held'): Submission
{
    $payload = ['lines' => [['product_id' => 1, 'odoo_product_id' => 42, 'product_name' => 'Tenderloin', 'uom' => 'kg', 'unit_cost' => 185000, 'counted' => $counted]], 'note' => null];
    $payload = [...StockCountDifferences::withSystem($payload, [42 => $snapshotQty], Carbon::parse($snapshotAt, 'UTC')), 'snapshot_sent_ids' => $sentIds];

    return stockInput($t, 'stock_count', $created, $status, null, $payload);
}

function approve($test, Submission $s)
{
    return $test->actingAs($test->t['user'])->post("/persetujuan/{$s->id}/setujui");
}

function line(Submission $s): array
{
    return Submission::withoutTenancy()->find($s->id)->payload['lines'][0];
}

it('does not approve a count while an input recorded before it is still undecided', function () {
    stockInput($this->t, 'waste', '2026-11-21 05:53:00', 'held');
    $count = countAt($this->t, '2026-11-21 05:54:00', 1, 9.8, '2026-11-21 05:54:05');

    approve($this, $count)->assertSessionHasErrors('submission');
    expect(session('errors')->first('submission'))->toContain('Waste Tenderloin 1,4 kg')->toContain('menunggu persetujuan');

    expect(Submission::withoutTenancy()->find($count->id)->status->value)->toBe('held');
    Queue::assertNothingPushed();
});

it('also waits for an earlier input that is still being sent or failed to send', function (string $status) {
    stockInput($this->t, 'waste', '2026-11-21 05:53:00', $status);
    $count = countAt($this->t, '2026-11-21 05:54:00', 1, 9.8, '2026-11-21 05:54:05');

    approve($this, $count)->assertSessionHasErrors('submission');
})->with(['pending', 'sending', 'failed']);

it('takes off waste recorded before the count only once (the pilot case)', function () {
    stockInput($this->t, 'waste', '2026-11-21 05:53:00', 'sent', '2026-11-21 06:50:45');
    $count = countAt($this->t, '2026-11-21 05:54:00', 1, 9.8, '2026-11-21 05:54:05');

    approve($this, $count)->assertSessionHasNoErrors();

    expect(line($count))->toMatchArray(['snapshot_qty' => 9.8, 'system_qty' => 8.4, 'difference' => -7.4, 'value_difference' => -1369000]);
});

it('ends at the counted stock in Odoo after both are written', function () {
    stockInput($this->t, 'waste', '2026-11-21 05:53:00', 'sent', '2026-11-21 06:50:45');
    $count = countAt($this->t, '2026-11-21 05:54:00', 1, 9.8, '2026-11-21 05:54:05');
    approve($this, $count);

    // Odoo after the waste was scrapped: 9,8 - 1,4.
    $odoo = new FakeOdooGateway;
    $odoo->records['stock.quant'][1] = ['id' => 1, 'product_id' => 42, 'location_id' => 8, 'quantity' => 8.4];
    $this->app->instance(OdooGateway::class, $odoo);
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['odoo_stock_location_id' => 8]));
    app()->call([new PushSubmissionToOdoo($count->id), 'handle']);

    expect($odoo->records['stock.quant'][1]['quantity'])->toEqual(1);
});

it('keeps a rejected waste out: the missing meat stays a count difference', function () {
    stockInput($this->t, 'waste', '2026-11-21 05:53:00', 'rejected');
    $count = countAt($this->t, '2026-11-21 05:54:00', 1, 9.8, '2026-11-21 05:54:05');

    approve($this, $count)->assertSessionHasNoErrors();

    expect(line($count))->toMatchArray(['system_qty' => 9.8, 'difference' => -8.8]);
});

it('does not touch the count for waste that was already in Odoo when the stock was read', function () {
    $waste = stockInput($this->t, 'waste', '2026-11-21 05:50:00', 'sent', '2026-11-21 05:50:10');
    $count = countAt($this->t, '2026-11-21 05:54:00', 1, 8.4, '2026-11-21 05:54:05', [$waste->id]);

    approve($this, $count);

    expect(line($count))->toMatchArray(['system_qty' => 8.4, 'difference' => -7.4]);
});

it('adds back waste recorded after the count that Odoo already had when the stock was read', function () {
    $waste = stockInput($this->t, 'waste', '2026-11-21 05:55:00', 'sent', '2026-11-21 05:55:03');
    $count = countAt($this->t, '2026-11-21 05:54:00', 1, 8.4, '2026-11-21 05:56:00', [$waste->id]);

    approve($this, $count);

    expect(line($count))->toMatchArray(['system_qty' => 9.8, 'difference' => -8.8]);
});

it('ignores inputs recorded after the count that reach Odoo later', function () {
    stockInput($this->t, 'waste', '2026-11-21 05:55:00', 'held');
    stockInput($this->t, 'waste', '2026-11-21 05:56:00', 'sent', '2026-11-21 06:00:00');
    $count = countAt($this->t, '2026-11-21 05:54:00', 1, 9.8, '2026-11-21 05:54:05');

    approve($this, $count)->assertSessionHasNoErrors();

    expect(line($count))->toMatchArray(['system_qty' => 9.8, 'difference' => -8.8]);
});

it('adds a delivery received before the count that reached Odoo after the stock was read', function () {
    stockInput($this->t, 'receipt', '2026-11-21 05:53:00', 'sent', '2026-11-21 05:58:00');
    $count = countAt($this->t, '2026-11-21 05:54:00', 11.8, 9.8, '2026-11-21 05:54:05');

    approve($this, $count);

    expect(line($count))->toMatchArray(['system_qty' => 11.8, 'difference' => 0]);
});

it('settles an earlier count first and builds on what it applied', function () {
    $first = countAt($this->t, '2026-11-21 05:00:00', 5, 8, '2026-11-21 05:00:05');
    $second = countAt($this->t, '2026-11-21 06:00:00', 5, 8, '2026-11-21 06:00:05');

    approve($this, $second)->assertSessionHasErrors('submission');
    expect(session('errors')->first('submission'))->toContain('Hitung stok 1 barang');

    approve($this, $first)->assertSessionHasNoErrors();
    Submission::withoutTenancy()->whereKey($first->id)->update(['status' => 'sent', 'sent_at' => Carbon::parse('2026-11-21 07:00:00', 'UTC')]);
    approve($this, $second)->assertSessionHasNoErrors();

    expect(line($first)['difference'])->toEqual(-3)
        ->and(line($second))->toMatchArray(['system_qty' => 5, 'difference' => 0]);
});

it('shows back office what holds a count back and how the Odoo stock was adjusted', function () {
    $held = stockInput($this->t, 'waste', '2026-11-21 05:53:00', 'held');
    countAt($this->t, '2026-11-21 05:54:00', 1, 9.8, '2026-11-21 05:54:05');

    $this->actingAs($this->t['user'])->get('/persetujuan')
        ->assertInertia(fn ($page) => $page->where('items.1.type', 'stock_count')
            ->where('items.1.ready', false)
            ->where('items.1.blocked_by', fn ($b) => count($b) === 1 && str_contains($b[0], 'Waste Tenderloin 1,4 kg') && str_contains($b[0], 'menunggu persetujuan')));

    $held->forceFill(['status' => 'sent', 'sent_at' => Carbon::parse('2026-11-21 06:50:45', 'UTC')])->save();

    $this->actingAs($this->t['user'])->get('/persetujuan')
        ->assertInertia(fn ($page) => $page->where('items.0.ready', true)
            ->where('items.0.blocked_by', [])
            ->where('items.0.count_lines.0.system', 8.4)
            ->where('items.0.count_lines.0.difference', -7.4)
            ->where('items.0.count_adjustments', fn ($a) => count($a) === 1 && str_contains($a[0], 'Waste Tenderloin 1,4 kg')));
});

it('remembers which inputs Odoo already had when it reads the stock', function () {
    $odoo = new FakeOdooGateway;
    $odoo->records['stock.quant'][1] = ['id' => 1, 'product_id' => [42, 'Tenderloin'], 'location_id' => [8, 'OSOLO/Stock'], 'quantity' => 9.8];
    $this->app->instance(OdooGateway::class, $odoo);
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['odoo_stock_location_id' => 8]));
    $sent = stockInput($this->t, 'waste', '2026-11-21 05:00:00', 'sent', '2026-11-21 05:00:05');
    stockInput($this->t, 'waste', '2026-11-21 05:53:00', 'held');
    $count = makeStockCount($this->t);

    app()->call([new SnapshotStockCount($count->id), 'handle']);

    $p = Submission::withoutTenancy()->find($count->id)->payload;
    expect($p['snapshot_sent_ids'])->toBe([$sent->id])
        ->and($p['lines'][0]['snapshot_qty'])->toEqual(9.8);
});

it('reads the stock again later while an input of the outlet is being written to Odoo', function () {
    $odoo = new FakeOdooGateway;
    $odoo->records['stock.quant'][1] = ['id' => 1, 'product_id' => [42, 'Tenderloin'], 'location_id' => [8, 'OSOLO/Stock'], 'quantity' => 9.8];
    $this->app->instance(OdooGateway::class, $odoo);
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['odoo_stock_location_id' => 8]));
    stockInput($this->t, 'waste', '2026-11-21 05:53:00', 'sending');
    $count = makeStockCount($this->t);

    $job = (new SnapshotStockCount($count->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased();
    expect(Submission::withoutTenancy()->find($count->id)->payload)->not->toHaveKey('snapshot_at');
});
