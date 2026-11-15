<?php

use App\Models\Submission;
use App\Models\Supplier;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\SyncSuppliers;
use App\Tenancy\CurrentTenant;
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

it('only lists the device tenant\'s products to request', function () {
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->get('/staf/minta')
        ->assertInertia(fn ($page) => $page->has('products', 1)->where('products.0.name', 'Ribs'));
});

it('rejects a request for another tenant\'s product', function () {
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->post('/staf/minta', [
        'client_ref' => 'iso-m-1',
        'lines' => [['product_id' => $this->ownProduct->id, 'quantity' => 1], ['product_id' => $this->foreignProduct->id, 'quantity' => 4]],
        'needed_by' => now(config('app.display_timezone'))->addDay()->toDateString(),
    ])->assertSessionHasErrors('lines.1.product_id');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('does not offer or accept another tenant\'s supplier, even one with the same company id', function () {
    $request = makePurchaseRequest($this->a);
    makeSupplier($this->b, 9, 'Supplier Lain', [24]);

    $this->actingAs($this->a['user'])->get('/persetujuan')
        ->assertInertia(fn ($page) => $page->where('items.0.suppliers', []));
    $this->actingAs($this->a['user'])->post("/persetujuan/{$request->id}/setujui", ['odoo_partner_id' => 9])
        ->assertSessionHasErrors('odoo_partner_id');

    expect(Submission::withoutTenancy()->find($request->id)->status->value)->toBe('held');
});

it('does not show or decide another tenant\'s request', function () {
    $foreign = makePurchaseRequest($this->b);
    makeSupplier($this->a, 5, 'CV Sumber Pangan', [24]);

    $this->actingAs($this->a['user'])->get('/persetujuan')->assertInertia(fn ($page) => $page->has('items', 0));
    $this->actingAs($this->a['user'])->post("/persetujuan/{$foreign->id}/setujui", ['odoo_partner_id' => 5])->assertNotFound();

    expect(Submission::withoutTenancy()->find($foreign->id)->status->value)->toBe('held');
});

it('keeps another tenant\'s copy of the same Odoo supplier when syncing', function () {
    $foreign = makeSupplier($this->b, 5, 'CV Sumber Pangan', [24]);
    $odoo = new FakeOdooGateway;
    $odoo->records['res.partner'][5] = ['id' => 5, 'display_name' => 'CV Sumber Pangan', 'supplier_rank' => 1, 'company_id' => false];
    $this->app->instance(OdooGateway::class, $odoo);

    app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => app(SyncSuppliers::class)->forTenant());

    expect(Supplier::withoutTenancy()->find($foreign->id))->not->toBeNull()
        ->and(Supplier::withoutTenancy()->count())->toBe(2);
});
