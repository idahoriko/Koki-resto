<?php

use App\Jobs\SnapshotStockCount;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['stock.quant'] = [
        1 => ['id' => 1, 'product_id' => [42, 'Tenderloin'], 'location_id' => [8, 'OSOLO/Stock'], 'quantity' => 10],
        2 => ['id' => 2, 'product_id' => [43, 'Kentang beku'], 'location_id' => [9, 'OBALI/Stock'], 'quantity' => 5],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->t = makeTenant();
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update([
        'odoo_company_id' => 24, 'odoo_stock_location_id' => 8,
    ]));
});

function snapshot(Submission $s): array
{
    app()->call([new SnapshotStockCount($s->id), 'handle']);

    return Submission::withoutTenancy()->find($s->id)->payload;
}

it('records the stock Odoo had at the outlet when the count was made, and the differences', function () {
    $p = snapshot(makeStockCount($this->t));

    expect($p['lines'][0])->toMatchArray(['system_qty' => 10, 'difference' => -2, 'value_difference' => -370000, 'percent' => -20, 'flagged' => true])
        // Nothing in Odoo at this outlet (the 5 kg are in another outlet's location).
        ->and($p['lines'][1])->toMatchArray(['system_qty' => 0, 'difference' => 12.5, 'value_difference' => 400000, 'percent' => null, 'flagged' => true])
        ->and($p['total_value_difference'])->toBe(30000)
        ->and($p['flagged'])->toBe(2)
        ->and($p['snapshot_at'])->not->toBeNull();
    expect(collect($this->odoo->contexts)->every(fn ($ctx) => $ctx === ['allowed_company_ids' => [24]]))->toBeTrue();
});

it('does not flag a difference within the tolerance', function () {
    $this->odoo->records['stock.quant'][1]['quantity'] = 8.1;

    $p = snapshot(makeStockCount($this->t));

    expect($p['lines'][0])->toMatchArray(['difference' => -0.1, 'flagged' => false])
        ->and($p['flagged'])->toBe(1);
});

it('reads Odoo only once per count and never after a decision', function () {
    $s = makeStockCount($this->t);
    snapshot($s);
    $this->odoo->records['stock.quant'][1]['quantity'] = 3;
    snapshot($s);

    expect(Submission::withoutTenancy()->find($s->id)->payload['lines'][0]['system_qty'])->toBe(10);

    $decided = makeStockCount($this->t, null, ['status' => 'rejected']);
    expect(snapshot($decided))->not->toHaveKey('snapshot_at');
});
