<?php

use App\Models\Submission;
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
