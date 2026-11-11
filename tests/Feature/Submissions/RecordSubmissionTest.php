<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
});

function postWaste($test, string $ref, int $value = 60000)
{
    return $test->actingAs($test->t['user'])->postJson('/submissions', [
        'client_ref' => $ref,
        'type' => 'waste',
        'outlet_id' => $test->t['outlet']->id,
        'payload' => wastePayload($value),
    ]);
}

it('stores a submission once when the device retries with the same client_ref', function () {
    $first = postWaste($this, 'tablet-solo-0001')->assertCreated();
    $second = postWaste($this, 'tablet-solo-0001')->assertOk();

    expect($second->json('id'))->toBe($first->json('id'))
        ->and(Submission::withoutTenancy()->count())->toBe(1);
    Queue::assertPushed(PushSubmissionToOdoo::class, 1);
});

it('queues small waste straight to Odoo', function () {
    postWaste($this, 'r-1', 60000)->assertCreated()->assertJsonPath('status', 'pending');

    Queue::assertPushed(PushSubmissionToOdoo::class);
});

it('holds waste above the approval threshold instead of sending it', function () {
    postWaste($this, 'r-2', 462500)->assertCreated()->assertJsonPath('status', 'held');

    Queue::assertNothingPushed();
});

it('requires a signed-in user', function () {
    $this->postJson('/submissions', [])->assertUnauthorized();
});
