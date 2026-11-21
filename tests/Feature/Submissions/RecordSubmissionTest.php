<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->product = makeProduct($this->t, ['unit_cost' => 185000]);
});

function postWaste($test, string $ref, float $quantity = 0.3, array $extra = [])
{
    return $test->actingAs($test->t['user'])->postJson('/submissions', [
        'client_ref' => $ref,
        'type' => 'waste',
        'outlet_id' => $test->t['outlet']->id,
        'payload' => [...wastePayload($test->product, $quantity), ...$extra],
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
    postWaste($this, 'r-1', 0.3)->assertCreated()->assertJsonPath('status', 'pending');

    Queue::assertPushed(PushSubmissionToOdoo::class);
});

it('holds waste above the approval threshold instead of sending it', function () {
    // This API takes no photo upload; the photo rule is covered in StaffWasteTest.
    config(['odoo.waste_photo_threshold' => 1_000_000]);
    postWaste($this, 'r-2', 2.5)->assertCreated()->assertJsonPath('status', 'held');

    Queue::assertNothingPushed();
});

it('prices waste on the server and ignores a value sent by the client', function () {
    config(['odoo.waste_photo_threshold' => 1_000_000]);
    postWaste($this, 'r-3', 2.5, ['estimated_value' => 1000, 'odoo_product_id' => 999])
        ->assertCreated()
        ->assertJsonPath('status', 'held')
        ->assertJsonPath('payload.estimated_value', 462500)
        ->assertJsonPath('payload.odoo_product_id', $this->product->odoo_product_id);
});

it('asks for a photo of waste above the photo threshold here too', function () {
    postWaste($this, 'r-5', 1)->assertUnprocessable()->assertJsonValidationErrors('photo');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('rejects waste without a known product', function () {
    $this->actingAs($this->t['user'])->postJson('/submissions', [
        'client_ref' => 'r-4',
        'type' => 'waste',
        'outlet_id' => $this->t['outlet']->id,
        'payload' => ['quantity' => 1, 'estimated_value' => 10],
    ])->assertUnprocessable()->assertJsonValidationErrors('payload.product_id');
});

it('requires a signed-in user', function () {
    $this->postJson('/submissions', [])->assertUnauthorized();
});
