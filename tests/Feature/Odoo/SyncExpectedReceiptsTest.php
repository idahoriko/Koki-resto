<?php

use App\Models\ExpectedReceipt;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\SyncExpectedReceipts;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    $incoming = ['picking_type_code' => 'incoming', 'state' => 'assigned', 'company_id' => 24, 'origin' => false, 'partner_id' => false, 'scheduled_date' => false];
    $this->odoo->records['stock.picking'] = [
        7 => ['id' => 7, 'name' => 'WH/IN/00007', 'origin' => 'P00034', 'partner_id' => [5, 'CV Sumber Pangan'], 'scheduled_date' => '2026-11-15 02:00:00'] + $incoming,
        8 => ['id' => 8, 'name' => 'WH/IN/00008', 'state' => 'done'] + $incoming,
        9 => ['id' => 9, 'name' => 'OBALI/IN/00001', 'company_id' => 25] + $incoming,
        10 => ['id' => 10, 'name' => 'WH/OUT/00001', 'picking_type_code' => 'outgoing'] + $incoming,
    ];
    $this->odoo->records['stock.move'] = [
        70 => ['id' => 70, 'picking_id' => [7, 'WH/IN/00007'], 'product_id' => [42, 'Tenderloin'], 'product_uom_qty' => 5, 'uom_id' => [12, 'kg'], 'state' => 'assigned'],
        71 => ['id' => 71, 'picking_id' => [7, 'WH/IN/00007'], 'product_id' => [43, 'Kentang beku'], 'product_uom_qty' => 10, 'uom_id' => [12, 'kg'], 'state' => 'cancel'],
        90 => ['id' => 90, 'picking_id' => [9, 'OBALI/IN/00001'], 'product_id' => [42, 'Tenderloin'], 'product_uom_qty' => 3, 'uom_id' => [12, 'kg'], 'state' => 'assigned'],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->tenant = app(CurrentTenant::class);
    $this->tenant->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['odoo_company_id' => 24]));
});

function syncReceipts($test): int
{
    return $test->tenant->run($test->t['tenant']->id, fn () => app(SyncExpectedReceipts::class)->forOutlet($test->t['outlet']->fresh()));
}

it('copies the open incoming deliveries of the outlet\'s Odoo company', function () {
    expect(syncReceipts($this))->toBe(1);

    $r = ExpectedReceipt::withoutTenancy()->sole();
    expect($r->outlet_id)->toBe($this->t['outlet']->id)
        ->and($r->odoo_picking_id)->toBe(7)
        ->and($r->origin)->toBe('P00034')
        ->and($r->supplier)->toBe('CV Sumber Pangan')
        ->and($r->scheduled_at->utc()->format('Y-m-d H:i'))->toBe('2026-11-15 02:00')
        ->and($r->lines)->toBe([['move_id' => 70, 'product_id' => 42, 'product' => 'Tenderloin', 'uom' => 'kg', 'ordered' => 5]]);
    expect(collect($this->odoo->contexts)->every(fn ($ctx) => $ctx === ['allowed_company_ids' => [24]]))->toBeTrue();
});

it('drops deliveries that are no longer open in Odoo', function () {
    makeExpectedReceipt($this->t, ['odoo_picking_id' => 6, 'name' => 'WH/IN/00006']);

    syncReceipts($this);

    expect(ExpectedReceipt::withoutTenancy()->pluck('odoo_picking_id')->all())->toBe([7]);
});

it('keeps a delivery marked as recorded while refreshing its lines', function () {
    $recorded = makeExpectedReceipt($this->t, ['lines' => []]);
    $s = makeSubmission($this->t, ['type' => 'receipt']);
    ExpectedReceipt::withoutTenancy()->whereKey($recorded->id)->update(['submission_id' => $s->id]);

    syncReceipts($this);

    $r = ExpectedReceipt::withoutTenancy()->sole();
    expect($r->submission_id)->toBe($s->id)->and($r->lines)->toHaveCount(1);
});

it('skips an outlet that is not linked to an Odoo company', function () {
    $this->tenant->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['odoo_company_id' => null]));

    expect(syncReceipts($this))->toBe(0)
        ->and($this->odoo->calls)->toBeEmpty();
});

it('syncs every linked outlet from the command', function () {
    config(['odoo.driver' => 'json2']);

    $this->artisan('odoo:sinkron-penerimaan')
        ->expectsOutputToContain('1 kiriman')
        ->assertSuccessful();

    expect(ExpectedReceipt::withoutTenancy()->count())->toBe(1);
});

it('does not wipe the list when Odoo is the in-memory fake', function () {
    makeExpectedReceipt($this->t, ['odoo_picking_id' => 6]);

    $this->artisan('odoo:sinkron-penerimaan')->assertSuccessful();

    expect(ExpectedReceipt::withoutTenancy()->count())->toBe(1);
});
