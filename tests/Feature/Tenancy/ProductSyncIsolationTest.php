<?php

use App\Models\Product;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\SyncProducts;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['res.company'][24] = ['id' => 24, 'name' => 'OBONK SOLO', 'parent_id' => false];
    $this->odoo->records['product.product'][42] = ['id' => 42, 'display_name' => 'Tenderloin', 'categ_id' => false, 'is_storable' => true,
        'purchase_ok' => true, 'company_id' => false, 'uom_id' => [12, 'kg'], 'standard_price' => 190000];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
});

it('does not switch off or rewrite another tenant\'s products when syncing', function () {
    $sameOdooId = makeProduct($this->b, ['odoo_product_id' => 42, 'name' => 'Daging B', 'unit_cost' => 1000]);
    $other = makeProduct($this->b, ['odoo_product_id' => 77, 'name' => 'Rendang']);

    app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => app(SyncProducts::class)->forTenant());

    expect(Product::withoutTenancy()->find($sameOdooId->id)->only(['name', 'active']))->toBe(['name' => 'Daging B', 'active' => true])
        ->and((float) Product::withoutTenancy()->find($sameOdooId->id)->unit_cost)->toBe(1000.0)
        ->and(Product::withoutTenancy()->find($other->id)->active)->toBeTrue()
        ->and(Product::withoutTenancy()->where('tenant_id', $this->a['tenant']->id)->pluck('odoo_product_id')->all())->toBe([42]);
});

it('does not let a device use another tenant\'s synced product', function () {
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => app(SyncProducts::class)->forTenant());
    $foreign = Product::withoutTenancy()->where('tenant_id', $this->b['tenant']->id)->sole();
    $staff = makeStaff($this->a, '2468');
    [, $token] = makeDevice($this->a);
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $staff->id, 'pin' => '2468']);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/waste')
        ->assertInertia(fn ($page) => $page->has('products', 0));
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/waste', [
        'client_ref' => 'iso-p-1', 'product_id' => $foreign->id, 'quantity' => 1, 'reason' => 'Basi / busuk',
    ])->assertSessionHasErrors('product_id');
});
