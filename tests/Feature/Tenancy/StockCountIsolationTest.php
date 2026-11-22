<?php

use App\Models\Outlet;
use App\Models\Submission;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->staffA = makeStaff($this->a, '2468');
    [, $this->tokenA] = makeDevice($this->a);
    $this->ownProduct = makeProduct($this->a, ['name' => 'Ribs']);
    $this->foreignProduct = makeProduct($this->b, ['name' => 'Rendang']);
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)
        ->post('/staf/masuk', ['staff_member_id' => $this->staffA->id, 'pin' => '2468']);
});

it('only lists the device tenant\'s products for counting', function () {
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->get('/staf/hitung')
        ->assertInertia(fn ($page) => $page->has('products', 1)->where('products.0.name', 'Ribs'));
});

it('rejects a count of another tenant\'s product', function () {
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->post('/staf/hitung', [
        'client_ref' => 'iso-c-1',
        'lines' => [['product_id' => $this->ownProduct->id, 'counted' => 1], ['product_id' => $this->foreignProduct->id, 'counted' => 4]],
    ])->assertSessionHasErrors('lines.1.product_id');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('does not show or decide another tenant\'s count', function () {
    $foreign = makeStockCount($this->b, [42 => 10, 43 => 0]);

    $this->actingAs($this->a['user'])->get('/persetujuan')->assertInertia(fn ($page) => $page->has('items', 0));
    $this->actingAs($this->a['user'])->post("/persetujuan/{$foreign->id}/setujui")->assertNotFound();

    expect(Submission::withoutTenancy()->find($foreign->id)->status->value)->toBe('held');
});

it('is not held back or shifted by inputs of another outlet or another tenant', function () {
    $otherOutlet = app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->a['tenant']->id]));
    $waste = ['product_id' => 1, 'odoo_product_id' => 42, 'product_name' => 'Tenderloin', 'uom' => 'kg', 'quantity' => 1.4, 'unit_cost' => 185000, 'estimated_value' => 259000];
    $earlier = Carbon::now()->subMinutes(5);
    foreach ([
        makeSubmission($this->a, ['type' => 'waste', 'status' => 'held', 'outlet_id' => $otherOutlet->id, 'payload' => $waste]),
        makeSubmission($this->b, ['type' => 'waste', 'status' => 'held', 'payload' => $waste]),
        makeSubmission($this->b, ['type' => 'waste', 'status' => 'sent', 'payload' => $waste]),
    ] as $s) {
        $s->forceFill(['created_at' => $earlier, 'recorded_at' => $earlier, 'sent_at' => $s->status->value === 'sent' ? now() : null])->save();
    }
    $count = makeStockCount($this->a, [42 => 10, 43 => 0]);

    $this->actingAs($this->a['user'])->post("/persetujuan/{$count->id}/setujui")->assertSessionHasNoErrors();

    expect(Submission::withoutTenancy()->find($count->id)->payload['lines'][0])->toMatchArray(['system_qty' => 10, 'difference' => -2]);
});
