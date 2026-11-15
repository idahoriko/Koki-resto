<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Odoo\Writers\StockCountWriter;
use App\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    // Odoo had 10 kg at count time; 3 kg were sold before back office approved.
    $this->odoo->records['stock.quant'] = [
        1 => ['id' => 1, 'product_id' => 42, 'location_id' => 8, 'quantity' => 7],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->t = makeTenant();
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update([
        'odoo_company_id' => 24, 'odoo_stock_location_id' => 8,
    ]));
});

function approvedCount($test, array $system = [42 => 10, 43 => 0]): Submission
{
    return makeStockCount($test->t, $system, ['status' => 'pending']);
}

function pushCount(Submission $s): Submission
{
    app()->call([new PushSubmissionToOdoo($s->id), 'handle']);

    return Submission::withoutTenancy()->find($s->id);
}

function quantAt(FakeOdooGateway $odoo, int $product): ?array
{
    return collect($odoo->records['stock.quant'])->first(fn ($q) => $q['product_id'] === $product && $q['location_id'] === 8);
}

it('applies the counted differences on top of what Odoo has now, so later sales are kept', function () {
    $s = pushCount(approvedCount($this));

    expect(quantAt($this->odoo, 42)['quantity'])->toEqual(5)   // 7 now, counted 2 kg short
        ->and(quantAt($this->odoo, 43)['quantity'])->toEqual(12.5)
        ->and($s->status->value)->toBe('sent')
        ->and($s->odoo_model)->toBe('stock.move')
        ->and($s->odoo_name)->toBe("Hitung stok APP:{$s->id}");
    expect($this->odoo->records['stock.move'])->toHaveCount(2)
        ->and(collect($this->odoo->records['stock.move'])->pluck('inventory_name')->unique()->all())->toBe(["Hitung stok APP:{$s->id}"]);
});

it('counts in the outlet\'s company with Odoo\'s inventory mode', function () {
    pushCount(approvedCount($this));

    expect($this->odoo->contexts)->toContain(['allowed_company_ids' => [24], 'inventory_mode' => true])
        ->and(collect($this->odoo->contexts)->every(fn ($ctx) => ($ctx['allowed_company_ids'] ?? null) === [24]))->toBeTrue();
});

it('does not apply a count twice when a retry finds its own adjustments', function () {
    $s = approvedCount($this);
    $writer = app(StockCountWriter::class);

    app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($writer, $s) {
        $writer->write($s->fresh(), $this->odoo);
        $writer->write($s->fresh(), $this->odoo);
    });

    expect(quantAt($this->odoo, 42)['quantity'])->toEqual(5)
        ->and($this->odoo->records['stock.move'])->toHaveCount(2);
});

it('leaves items without a difference alone', function () {
    $s = pushCount(approvedCount($this, [42 => 8, 43 => 12.5]));

    expect($s->status->value)->toBe('sent')
        ->and($s->odoo_name)->toBe('Tidak ada selisih')
        ->and($this->odoo->records['stock.move'] ?? [])->toBeEmpty()
        ->and(quantAt($this->odoo, 42)['quantity'])->toEqual(7);
});

it('stops when Odoo reports a conflict instead of applying', function () {
    $this->odoo->applyConflict = true;

    expect(fn () => pushCount(approvedCount($this)))->toThrow(OdooException::class, 'stock.inventory.conflict');
});

it('refuses a count before the Odoo stock was read', function () {
    $s = makeStockCount($this->t, null, ['status' => 'pending']);

    expect(fn () => pushCount($s))->toThrow(OdooException::class, 'stok Odoo');
    expect($this->odoo->records['stock.move'] ?? [])->toBeEmpty();
});
