<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Odoo\Writers\ReceiptWriter;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Storage::disk('local')->put('tenants/1/receipts/nota.jpg', 'jpeg-bytes');

    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['stock.picking'][7] = ['id' => 7, 'name' => 'WH/IN/00007', 'state' => 'assigned', 'note' => false];
    $this->odoo->records['stock.move'] = [
        70 => ['id' => 70, 'picking_id' => 7, 'state' => 'assigned', 'product_uom_qty' => 5, 'quantity' => 5],
        71 => ['id' => 71, 'picking_id' => 7, 'state' => 'assigned', 'product_uom_qty' => 10, 'quantity' => 10],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $this->t['outlet']->update(['odoo_company_id' => 24]));
    $this->staff = makeStaff($this->t);
});

function receiptSubmission($test, array $received = [4.8, 10], array $payload = []): Submission
{
    $lines = [
        ['move_id' => 70, 'product_id' => 42, 'product' => 'Tenderloin', 'uom' => 'kg', 'ordered' => 5],
        ['move_id' => 71, 'product_id' => 43, 'product' => 'Kentang beku', 'uom' => 'kg', 'ordered' => 10],
    ];
    foreach ($lines as $i => &$line) {
        $line['received'] = $received[$i];
        $line['difference'] = round($received[$i] - $line['ordered'], 3);
    }

    return makeSubmission($test->t, [
        'type' => 'receipt',
        'staff_member_id' => $test->staff->id,
        'payload' => [
            'odoo_picking_id' => 7, 'picking_name' => 'WH/IN/00007', 'origin' => 'P00034', 'supplier' => 'CV Sumber Pangan',
            'lines' => $lines, 'differences' => 1, 'photo_path' => 'tenants/1/receipts/nota.jpg', 'note' => 'Daging kurang',
            ...$payload,
        ],
    ]);
}

function pushReceipt(Submission $s): void
{
    app()->call([new PushSubmissionToOdoo($s->id), 'handle']);
}

it('validates the receipt with the counted quantities and lets Odoo keep the rest as a backorder', function () {
    $s = receiptSubmission($this);

    pushReceipt($s);

    $moves = $this->odoo->records['stock.move'];
    expect($moves[70])->toMatchArray(['quantity' => 4.8, 'picked' => true])
        ->and($moves[71])->toMatchArray(['quantity' => 10.0, 'picked' => true])
        ->and($this->odoo->records['stock.picking'][7]['state'])->toBe('done')
        ->and($this->odoo->validateContexts)->toBe([['allowed_company_ids' => [24], 'skip_backorder' => true]]);

    $fresh = Submission::withoutTenancy()->find($s->id);
    expect($fresh->status->value)->toBe('sent')
        ->and($fresh->odoo_model)->toBe('stock.picking')
        ->and($fresh->odoo_id)->toBe(7)
        ->and($fresh->odoo_name)->toBe('WH/IN/00007');
});

it('leaves a line that did not arrive for the backorder', function () {
    pushReceipt(receiptSubmission($this, [5, 0]));

    expect($this->odoo->records['stock.move'][71])->toMatchArray(['quantity' => 0.0, 'picked' => false]);
});

it('notes who received it and attaches the delivery note photo to the Odoo receipt', function () {
    $s = receiptSubmission($this);

    pushReceipt($s);

    $note = $this->odoo->records['stock.picking'][7]['note'];
    expect($note)->toContain("APP:{$s->id}")
        ->toContain('Dewi')
        ->toContain('Tenderloin: dipesan 5 kg, diterima 4,8 kg')
        ->toContain('Daging kurang');

    $attachment = array_values($this->odoo->records['ir.attachment'])[0];
    expect($attachment)->toMatchArray(['res_model' => 'stock.picking', 'res_id' => 7, 'mimetype' => 'image/jpeg'])
        ->and(base64_decode($attachment['raw']))->toBe('jpeg-bytes');
});

it('does nothing twice when a retry finds its own receipt already validated', function () {
    $s = receiptSubmission($this);
    $writer = app(ReceiptWriter::class);

    app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($writer, $s) {
        $writer->write($s->fresh(), $this->odoo);
        $result = $writer->write($s->fresh(), $this->odoo);
        expect($result->name)->toBe('WH/IN/00007');
    });

    expect($this->odoo->records['ir.attachment'])->toHaveCount(1)
        ->and($this->odoo->validateContexts)->toHaveCount(1)
        ->and(substr_count($this->odoo->records['stock.picking'][7]['note'], "APP:{$s->id}"))->toBe(1);
});

it('refuses a receipt that someone already validated directly in Odoo', function () {
    $this->odoo->records['stock.picking'][7]['state'] = 'done';

    expect(fn () => pushReceipt(receiptSubmission($this)))->toThrow(OdooException::class, 'sudah divalidasi langsung di Odoo');
    expect($this->odoo->records['stock.move'][70])->not->toHaveKey('picked');
});

it('stops when the delivery changed in Odoo after it was copied', function () {
    unset($this->odoo->records['stock.move'][71]);

    expect(fn () => pushReceipt(receiptSubmission($this)))->toThrow(OdooException::class, 'berubah di Odoo');
    expect($this->odoo->records['stock.picking'][7]['state'])->toBe('assigned');
});

it('stops when Odoo asks a question instead of validating', function () {
    $this->odoo->validateWizard = ['type' => 'ir.actions.act_window', 'res_model' => 'stock.backorder.confirmation'];

    expect(fn () => pushReceipt(receiptSubmission($this)))->toThrow(OdooException::class, 'stock.backorder.confirmation');
});

it('reads and writes only in the outlet\'s Odoo company', function () {
    pushReceipt(receiptSubmission($this));

    expect($this->odoo->contexts)->not->toBeEmpty()
        ->and(collect($this->odoo->contexts)->every(fn ($ctx) => ($ctx['allowed_company_ids'] ?? null) === [24]))->toBeTrue();
});
