<?php

use App\Models\Outlet;
use App\Models\Supplier;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\SyncSuppliers;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    // Odoo shows a partner to a company when it belongs to no company or to that one.
    $this->odoo->records['res.partner'] = [
        5 => ['id' => 5, 'display_name' => 'CV Sumber Pangan', 'supplier_rank' => 3, 'company_id' => false],
        6 => ['id' => 6, 'display_name' => 'UD Sayur Bali', 'supplier_rank' => 1, 'company_id' => [25, 'OBONK BALI']],
        8 => ['id' => 8, 'display_name' => 'Pelanggan Umum', 'supplier_rank' => 0, 'company_id' => false],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->tenant = app(CurrentTenant::class);
    $this->bali = $this->tenant->run($this->t['tenant']->id, fn () => Outlet::factory()->create([
        'tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali', 'odoo_company_id' => 25,
    ]));
});

function syncSuppliers($test): int
{
    return $test->tenant->run($test->t['tenant']->id, fn () => app(SyncSuppliers::class)->forTenant());
}

it('copies the suppliers each outlet company can buy from in Odoo', function () {
    expect(syncSuppliers($this))->toBe(2);

    $suppliers = Supplier::withoutTenancy()->orderBy('odoo_partner_id')->get();
    expect($suppliers->pluck('name')->all())->toBe(['CV Sumber Pangan', 'UD Sayur Bali'])
        ->and($suppliers[0]->odoo_company_ids)->toBe([24, 25])
        ->and($suppliers[1]->odoo_company_ids)->toBe([25])
        ->and($suppliers[0]->tenant_id)->toBe($this->t['tenant']->id);
    expect($this->odoo->contexts)->toBe([['allowed_company_ids' => [24]], ['allowed_company_ids' => [25]]]);
});

it('offers an outlet only the suppliers of its own company', function () {
    syncSuppliers($this);

    $this->tenant->run($this->t['tenant']->id, function () {
        expect(Supplier::forOutlet($this->t['outlet'])->pluck('name')->all())->toBe(['CV Sumber Pangan'])
            ->and(Supplier::forOutlet($this->bali)->pluck('name')->all())->toBe(['CV Sumber Pangan', 'UD Sayur Bali']);
    });
});

it('drops suppliers that are archived or no longer suppliers in Odoo', function () {
    syncSuppliers($this);
    unset($this->odoo->records['res.partner'][6]);

    expect(syncSuppliers($this))->toBe(1)
        ->and(Supplier::withoutTenancy()->pluck('odoo_partner_id')->all())->toBe([5]);
});

it('keeps the list when no outlet is linked to an Odoo company', function () {
    syncSuppliers($this);
    $this->tenant->run($this->t['tenant']->id, fn () => Outlet::query()->update(['odoo_company_id' => null]));
    $this->odoo->calls = [];

    expect(syncSuppliers($this))->toBe(0)
        ->and($this->odoo->calls)->toBeEmpty()
        ->and(Supplier::withoutTenancy()->count())->toBe(2);
});

it('syncs every tenant from the command', function () {
    config(['odoo.driver' => 'json2']);

    $this->artisan('odoo:sinkron-supplier')
        ->expectsOutputToContain('2 supplier')
        ->assertSuccessful();

    expect(Supplier::withoutTenancy()->count())->toBe(2);
});

it('does not wipe the list when Odoo is the in-memory fake', function () {
    syncSuppliers($this);

    $this->artisan('odoo:sinkron-supplier')->assertSuccessful();

    expect(Supplier::withoutTenancy()->count())->toBe(2);
});
