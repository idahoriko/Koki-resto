<?php

use App\Models\Outlet;
use App\Models\Submission;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    makeSubmission($this->a);
    makeSubmission($this->a);
    makeSubmission($this->b);
});

it('only lists submissions of the signed-in tenant', function () {
    $response = $this->actingAs($this->a['user'])->getJson('/submissions')->assertOk();

    expect($response->json())->toHaveCount(2)
        ->and(collect($response->json())->pluck('tenant_id')->unique()->all())->toBe([$this->a['tenant']->id]);
});

it('returns nothing when no tenant is in context', function () {
    expect(Submission::count())->toBe(0)
        ->and(Outlet::count())->toBe(0);
});

it('scopes queries to the tenant in context', function () {
    $count = app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => Submission::count());

    expect($count)->toBe(1);
});

it('rejects an outlet that belongs to another tenant', function () {
    $this->actingAs($this->a['user'])->postJson('/submissions', [
        'client_ref' => 'dev-1-0001',
        'type' => 'waste',
        'outlet_id' => $this->b['outlet']->id,
        'payload' => wastePayload(makeProduct($this->a)),
    ])->assertUnprocessable()->assertJsonValidationErrors('outlet_id');

    expect(Submission::withoutTenancy()->count())->toBe(3);
});

it('refuses to create a record for another tenant', function () {
    app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => Submission::create([
        'tenant_id' => $this->b['tenant']->id,
        'outlet_id' => $this->b['outlet']->id,
        'type' => 'waste',
        'client_ref' => 'cross-1',
        'payload' => [],
    ]));
})->throws(LogicException::class);

it('cannot find another tenant\'s record by id', function () {
    $foreign = Submission::withoutTenancy()->where('tenant_id', $this->b['tenant']->id)->first();

    $found = app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => Submission::find($foreign->id));

    expect($found)->toBeNull();
});

it('rejects waste priced from another tenant\'s product', function () {
    $this->actingAs($this->a['user'])->postJson('/submissions', [
        'client_ref' => 'dev-1-0002',
        'type' => 'waste',
        'outlet_id' => $this->a['outlet']->id,
        'payload' => wastePayload(makeProduct($this->b)),
    ])->assertUnprocessable()->assertJsonValidationErrors('payload.product_id');
});
