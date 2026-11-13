<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Outlet;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\Json2OdooGateway;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['product.product'][42] = ['id' => 42, 'uom_id' => [12, 'kg']];
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->t = makeTenant();
});

it('writes waste into the outlet\'s own Odoo company', function () {
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['odoo_company_id' => 24]));
    $s = makeSubmission($this->t);

    app()->call([new PushSubmissionToOdoo($s->id), 'handle']);

    expect(Submission::withoutTenancy()->find($s->id)->status->value)->toBe('sent')
        ->and($this->odoo->contexts)->not->toBeEmpty()
        ->and(collect($this->odoo->contexts)->every(fn ($ctx) => $ctx === ['allowed_company_ids' => [24]]))->toBeTrue();
});

it('refuses to send waste for an outlet that is not linked to an Odoo company', function () {
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['odoo_company_id' => null]));
    $s = makeSubmission($this->t);

    expect(fn () => app()->call([new PushSubmissionToOdoo($s->id), 'handle']))
        ->toThrow(OdooException::class, 'belum dihubungkan ke perusahaan Odoo');
    expect($this->odoo->records['stock.move'] ?? [])->toBeEmpty();
});

it('sends the company context with JSON-2 reads and creates', function () {
    Http::fake(['odoo.test/json/2/*' => Http::response([7])]);
    $odoo = new Json2OdooGateway(['url' => 'https://odoo.test', 'database' => 'db', 'api_key' => 'k']);

    $odoo->searchRead('stock.move', [], ['id'], 1, ['allowed_company_ids' => [24]]);
    $odoo->create('stock.move', ['product_id' => 1], ['allowed_company_ids' => [24]]);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'search_read') && $r->data()['context'] === ['allowed_company_ids' => [24]]);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'create') && $r->data()['context'] === ['allowed_company_ids' => [24]]);
});

it('links outlets to Odoo companies, warehouses, and the "Scrap" location by name', function () {
    $this->odoo->records['res.company'] = [
        1 => ['id' => 1, 'name' => 'PT Koki', 'scrap_location_id' => [4, 'Scrap']],
        24 => ['id' => 24, 'name' => 'OBONK SOLO', 'scrap_location_id' => [61, 'OBONK SOLO: Scrap']],
        34 => ['id' => 34, 'name' => 'POS OBONK SOLO', 'scrap_location_id' => [80, 'POS: Scrap']],
    ];
    $this->odoo->records['stock.location'] = [
        60 => ['id' => 60, 'company_id' => 24, 'usage' => 'inventory', 'name' => 'Inventory adjustment'],
        62 => ['id' => 62, 'company_id' => 24, 'usage' => 'inventory', 'name' => 'Scrap'],
    ];
    $this->odoo->records['stock.warehouse'] = [
        9 => ['id' => 9, 'company_id' => 24, 'lot_stock_id' => [57, 'OSOLO/Stock']],
    ];
    $solo = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => tap($this->t['outlet'])->update([
        'name' => 'Obonk Solo', 'odoo_company_id' => null, 'odoo_stock_location_id' => null, 'odoo_scrap_location_id' => null,
    ]));
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create([
        'tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali', 'odoo_company_id' => null,
    ]));

    $this->artisan('odoo:sinkron-outlet')->expectsOutputToContain('Obonk Bali')->assertFailed();

    $solo = Outlet::withoutTenancy()->find($solo->id);
    expect($solo->only(['odoo_company_id', 'odoo_pos_company_id', 'odoo_warehouse_id', 'odoo_stock_location_id', 'odoo_scrap_location_id']))
        ->toBe(['odoo_company_id' => 24, 'odoo_pos_company_id' => 34, 'odoo_warehouse_id' => 9, 'odoo_stock_location_id' => 57, 'odoo_scrap_location_id' => 62])
        ->and(Outlet::withoutTenancy()->find($bali->id)->odoo_company_id)->toBeNull();
});

it('falls back to Odoo\'s company scrap location when there is no location named Scrap', function () {
    $this->odoo->records['res.company'] = [24 => ['id' => 24, 'name' => 'OBONK SOLO', 'scrap_location_id' => [61, 'Inventory adjustment']]];
    $this->odoo->records['stock.warehouse'] = [9 => ['id' => 9, 'company_id' => 24, 'lot_stock_id' => [57, 'OSOLO/Stock']]];
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['name' => 'Obonk Solo']));

    $this->artisan('odoo:sinkron-outlet')->assertSuccessful();

    expect(Outlet::withoutTenancy()->find($this->t['outlet']->id)->odoo_scrap_location_id)->toBe(61);
});
