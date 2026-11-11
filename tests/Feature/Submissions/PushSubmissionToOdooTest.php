<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->t = makeTenant();
});

function runPush(Submission $s): void
{
    app()->call([new PushSubmissionToOdoo($s->id), 'handle']);
}

it('writes waste to Odoo as a validated scrap and records the reference', function () {
    $s = makeSubmission($this->t);

    runPush($s);

    $fresh = Submission::withoutTenancy()->find($s->id);
    expect($fresh->status->value)->toBe('sent')
        ->and($fresh->odoo_model)->toBe('stock.scrap')
        ->and($fresh->odoo_name)->toBe('SP/00001')
        ->and($this->odoo->records['stock.scrap'][1])->toMatchArray([
            'product_id' => 42,
            'scrap_qty' => 1.5,
            'location_id' => 8,
            'origin' => 'APP:'.$s->id,
            'state' => 'done',
        ]);
});

it('does not create a second scrap when the job runs again after a lost response', function () {
    $s = makeSubmission($this->t);
    runPush($s);

    // Simulate a worker that crashed after Odoo saved the record but before we marked it sent.
    Submission::withoutTenancy()->whereKey($s->id)->update(['status' => 'pending']);
    runPush($s);

    expect($this->odoo->records['stock.scrap'])->toHaveCount(1)
        ->and(Submission::withoutTenancy()->find($s->id)->status->value)->toBe('sent');
});

it('skips submissions that are held for approval', function () {
    $s = makeSubmission($this->t, ['status' => 'held']);

    runPush($s);

    expect($this->odoo->records)->toBeEmpty();
});

it('marks the submission failed with the reason when all retries are used', function () {
    $s = makeSubmission($this->t);

    (new PushSubmissionToOdoo($s->id))->failed(new RuntimeException('Odoo tidak bisa dihubungi'));

    $fresh = Submission::withoutTenancy()->find($s->id);
    expect($fresh->status->value)->toBe('failed')
        ->and($fresh->last_error)->toBe('Odoo tidak bisa dihubungi');
});
