<?php

use App\Models\Submission;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->heldB = makeSubmission($this->b, ['status' => 'held']);
});

it('does not show another tenant\'s held inputs', function () {
    makeSubmission($this->a, ['status' => 'held']);

    $this->actingAs($this->a['user'])->get('/persetujuan')
        ->assertInertia(fn ($page) => $page->has('items', 1));
});

it('cannot approve or reject another tenant\'s input', function () {
    $this->actingAs($this->a['user'])->post("/persetujuan/{$this->heldB->id}/setujui")->assertNotFound();
    $this->actingAs($this->a['user'])->post("/persetujuan/{$this->heldB->id}/tolak", ['note' => 'x'])->assertNotFound();

    expect(Submission::withoutTenancy()->find($this->heldB->id)->status->value)->toBe('held');
    Queue::assertNothingPushed();
});
