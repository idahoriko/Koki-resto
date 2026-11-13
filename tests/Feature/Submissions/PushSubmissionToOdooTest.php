<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['product.product'][42] = ['id' => 42, 'uom_id' => [12, 'kg']];
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->t = makeTenant();
});

function runPush(Submission $s): void
{
    app()->call([new PushSubmissionToOdoo($s->id), 'handle']);
}

it('writes waste to Odoo 20 as a scrapped stock move and records the reference', function () {
    $s = makeSubmission($this->t);

    runPush($s);

    $fresh = Submission::withoutTenancy()->find($s->id);
    expect($fresh->status->value)->toBe('sent')
        ->and($fresh->odoo_model)->toBe('stock.move')
        ->and($fresh->odoo_name)->toBe('SP/00001')
        ->and($this->odoo->records['stock.move'][1])->toMatchArray([
            'product_id' => 42,
            'product_uom_qty' => 1.5,
            'quantity' => 1.5,
            'uom_id' => 12,
            'location_id' => 8,
            'location_dest_id' => 16,
            'origin' => 'APP:'.$s->id,
            'state' => 'done',
            'is_scrap' => true,
        ]);
});

it('finishes a draft scrap left by a crash instead of creating a second one', function () {
    $s = makeSubmission($this->t);
    // A previous attempt created the move, then died before action_scrap (JSON-2 commits each call).
    $this->odoo->create('stock.move', ['product_id' => 42, 'origin' => 'APP:'.$s->id]);

    runPush($s);

    expect($this->odoo->records['stock.move'])->toHaveCount(1)
        ->and($this->odoo->records['stock.move'][1]['state'])->toBe('done');
});

it('reports a stock shortage in plain words and leaves the input to retry', function () {
    $this->odoo->scrapShortage = true;
    $s = makeSubmission($this->t);

    expect(fn () => runPush($s))->toThrow(OdooException::class, 'Stok di Odoo tidak cukup');
});

it('does not create a second scrap when the job runs again after a lost response', function () {
    $s = makeSubmission($this->t);
    runPush($s);

    // Simulate a worker that crashed after Odoo saved the record but before we marked it sent.
    Submission::withoutTenancy()->whereKey($s->id)->update(['status' => 'pending']);
    runPush($s);

    expect($this->odoo->records['stock.move'])->toHaveCount(1)
        ->and(Submission::withoutTenancy()->find($s->id)->status->value)->toBe('sent');
});

it('skips submissions that are held for approval', function () {
    $s = makeSubmission($this->t, ['status' => 'held']);

    runPush($s);

    expect($this->odoo->records['stock.move'] ?? [])->toBeEmpty()
        ->and($this->odoo->calls)->toBeEmpty();
});

it('marks the submission failed with the reason when all retries are used', function () {
    $s = makeSubmission($this->t);

    (new PushSubmissionToOdoo($s->id))->failed(new RuntimeException('Odoo tidak bisa dihubungi'));

    $fresh = Submission::withoutTenancy()->find($s->id);
    expect($fresh->status->value)->toBe('failed')
        ->and($fresh->last_error)->toBe('Odoo tidak bisa dihubungi');
});
