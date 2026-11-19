<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\SyncProducts;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    // PT Koki (1) is the parent of the outlet companies OBONK SOLO (24) and OBONK BALI (25).
    $this->odoo->records['res.company'] = [
        1 => ['id' => 1, 'name' => 'PT Koki', 'parent_id' => false],
        24 => ['id' => 24, 'name' => 'OBONK SOLO', 'parent_id' => [1, 'PT Koki']],
        25 => ['id' => 25, 'name' => 'OBONK BALI', 'parent_id' => [1, 'PT Koki']],
    ];
    $storable = ['is_storable' => true, 'purchase_ok' => true, 'company_id' => false, 'uom_id' => [12, 'kg']];
    $this->odoo->records['product.product'] = [
        42 => ['id' => 42, 'display_name' => '[DG01] Tenderloin', 'categ_id' => [3, 'Goods / Daging'],
            'standard_price' => FakeOdooGateway::perCompany([1 => 185000, 24 => 190000])] + $storable,
        43 => ['id' => 43, 'display_name' => 'Kentang beku', 'categ_id' => [4, 'Goods / Sayur & umbi'],
            'standard_price' => FakeOdooGateway::perCompany([25 => 30000])] + $storable,
        44 => ['id' => 44, 'display_name' => 'Saus BBQ Obonk', 'categ_id' => [5, 'Saus'], 'uom_id' => [20, 'L'],
            'purchase_ok' => false, 'company_id' => [25, 'OBONK BALI'], 'standard_price' => FakeOdooGateway::perCompany([25 => 45000])] + $storable,
        50 => ['id' => 50, 'display_name' => 'Steak sirloin (menu)', 'categ_id' => false, 'is_storable' => false,
            'standard_price' => FakeOdooGateway::perCompany([1 => 60000])] + $storable,
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->tenant = app(CurrentTenant::class);
    $this->solo = $this->t['outlet'];
    $this->bali = $this->tenant->run($this->t['tenant']->id, fn () => Outlet::factory()->create([
        'tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali', 'odoo_company_id' => 25,
    ]));
});

function syncProducts($test): int
{
    return $test->tenant->run($test->t['tenant']->id, fn () => app(SyncProducts::class)->forTenant());
}

function synced(int $odooId): Product
{
    return Product::withoutTenancy()->where('odoo_product_id', $odooId)->sole();
}

it('copies the stocked products each outlet company can use', function () {
    expect(syncProducts($this))->toBe(3);

    expect(Product::withoutTenancy()->orderBy('odoo_product_id')->pluck('odoo_product_id')->all())->toBe([42, 43, 44]);
    expect(synced(42)->toArray())->toMatchArray([
        'tenant_id' => $this->t['tenant']->id, 'name' => 'Tenderloin', 'uom' => 'kg', 'category' => 'Daging',
        'purchasable' => true, 'active' => true, 'odoo_company_ids' => [24, 25],
    ])->and(synced(44)->toArray())->toMatchArray(['name' => 'Saus BBQ Obonk', 'uom' => 'L', 'purchasable' => false, 'odoo_company_ids' => [25]])
        ->and(synced(42)->synced_at)->not->toBeNull();
});

it('keeps each outlet company\'s own cost and falls back to the parent company\'s', function () {
    syncProducts($this);

    expect(synced(42)->costs)->toEqual([24 => 190000])
        ->and((float) synced(42)->unit_cost)->toBe(185000.0)
        ->and(synced(42)->costFor($this->solo))->toBe(190000.0)
        ->and(synced(42)->costFor($this->bali))->toBe(185000.0);
});

it('falls back to the average outlet cost when the parent company has none', function () {
    syncProducts($this);

    expect((float) synced(43)->unit_cost)->toBe(30000.0)
        ->and(synced(43)->costFor($this->solo))->toBe(30000.0)
        ->and((float) synced(44)->unit_cost)->toBe(45000.0);
});

it('reads each company on its own, so Odoo decides what each outlet may use', function () {
    syncProducts($this);

    $companies = collect($this->odoo->contexts)->pluck('allowed_company_ids')->filter()->map(fn ($ids) => implode(',', $ids))->all();
    expect($companies)->toContain('24')->toContain('25')->toContain('1');
});

it('switches off products that left Odoo and back on when they return, keeping their rows', function () {
    $old = makeProduct($this->t, ['odoo_product_id' => 99, 'name' => 'Produk lama']);
    syncProducts($this);
    expect(Product::withoutTenancy()->find($old->id)->active)->toBeFalse();

    unset($this->odoo->records['product.product'][42]);
    syncProducts($this);
    expect(synced(42)->active)->toBeFalse();

    $this->odoo->records['product.product'][42] = ['id' => 42, 'display_name' => 'Tenderloin', 'categ_id' => false, 'is_storable' => true,
        'purchase_ok' => true, 'company_id' => false, 'uom_id' => [12, 'kg'], 'standard_price' => 0];
    syncProducts($this);
    expect(synced(42)->active)->toBeTrue()
        ->and(Product::withoutTenancy()->where('odoo_product_id', 42)->count())->toBe(1);
});

it('leaves the catalog alone when Odoo returns no products at all', function () {
    $kept = makeProduct($this->t, ['odoo_product_id' => 99]);
    $this->odoo->records['product.product'] = [];

    expect(syncProducts($this))->toBe(0)
        ->and(Product::withoutTenancy()->find($kept->id)->active)->toBeTrue();
});

it('does nothing when no outlet is linked to an Odoo company', function () {
    $this->tenant->run($this->t['tenant']->id, fn () => Outlet::query()->update(['odoo_company_id' => null]));

    expect(syncProducts($this))->toBe(0)
        ->and($this->odoo->calls)->toBeEmpty();
});

it('syncs every tenant from the command', function () {
    config(['odoo.driver' => 'json2']);

    $this->artisan('odoo:sinkron-produk')->expectsOutputToContain('3 produk')->assertSuccessful();

    expect(Product::withoutTenancy()->count())->toBe(3);
});

it('does not touch the catalog when Odoo is the in-memory fake', function () {
    $kept = makeProduct($this->t, ['odoo_product_id' => 99]);

    $this->artisan('odoo:sinkron-produk')->assertSuccessful();

    expect(Product::withoutTenancy()->find($kept->id)->active)->toBeTrue()
        ->and(Product::withoutTenancy()->count())->toBe(1);
});
