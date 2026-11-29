<?php

use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

// The back office home only ever shows the signed-in user's own tenant: its outlets, inputs, and deliveries.

beforeEach(function () {
    Queue::fake();
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');

    // Everything that would show up on tenant B's home.
    $this->failedB = makeSubmission($this->b, ['payload' => ['product_name' => 'Iga', 'uom' => 'kg', 'quantity' => 3, 'estimated_value' => 900000]]);
    $this->failedB->forceFill(['status' => 'failed', 'last_error' => 'rahasia B'])->save();
    makePurchaseRequest($this->b);
    makePurchaseRequest($this->b);
    makeExpectedReceipt($this->b, ['scheduled_at' => now()->subDays(2)]);
});

it('does not show another tenant\'s outlets, inputs, or deliveries', function () {
    $this->actingAs($this->a['user'])->get('/dashboard')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('outlets', 1)
            ->where('outlets.0.name', $this->a['outlet']->name)
            ->where('outlets.0.held', 0)
            ->where('outlets.0.failed', 0)
            ->where('outlets.0.waste_today', 0)
            ->where('outlets.0.deliveries', ['done' => 0, 'due' => 0, 'late' => 0])
            ->where('outlets.0.alert', false)
            ->has('attention', 0)
            ->where('heldCount', 0));
});

it('cannot send another tenant\'s failed input again', function () {
    $this->actingAs($this->a['user'])->post("/input/{$this->failedB->id}/kirim-ulang")->assertNotFound();

    expect(Submission::withoutTenancy()->find($this->failedB->id)->status->value)->toBe('failed');
    Queue::assertNothingPushed();
});

it('shows nothing to a user without a tenant', function () {
    $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()
        ->assertInertia(fn ($page) => $page->has('outlets', 0)->has('attention', 0)->where('heldCount', 0));
});
