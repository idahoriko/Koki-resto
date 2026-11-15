<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Odoo\Writers\PurchaseRequestWriter;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 03:20:00', 'UTC'));
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['product.product'] = [
        42 => ['id' => 42, 'uom_id' => [12, 'kg']],
        43 => ['id' => 43, 'uom_id' => [12, 'kg']],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['user']->update(['name' => 'Rina']);
    $this->staff = makeStaff($this->t);
    $this->request = makePurchaseRequest($this->t, ['staff_member_id' => $this->staff->id, 'status' => 'pending']);
    $this->request->forceFill([
        'payload' => [...$this->request->payload, 'odoo_partner_id' => 5, 'supplier_name' => 'CV Sumber Pangan'],
        'decided_by' => $this->t['user']->id,
        'decided_at' => now(),
    ])->save();
});

function pushRequest(Submission $s): void
{
    app()->call([new PushSubmissionToOdoo($s->id), 'handle']);
}

it('creates a draft RFQ in the outlet\'s company with the requested amounts and date', function () {
    pushRequest($this->request);

    $po = $this->odoo->records['purchase.order'][1];
    expect($po)->toMatchArray(['partner_id' => 5, 'origin' => 'APP:'.$this->request->id, 'state' => 'draft'])
        ->and($po['order_line'])->toBe([
            // Needed on 16 Nov: 09.00 WIB is 02.00 UTC.
            [0, 0, ['product_id' => 42, 'product_qty' => 5.0, 'uom_id' => 12, 'date_planned' => '2026-11-16 02:00:00']],
            [0, 0, ['product_id' => 43, 'product_qty' => 12.5, 'uom_id' => 12, 'date_planned' => '2026-11-16 02:00:00']],
        ])
        ->and(collect($this->odoo->contexts)->every(fn ($ctx) => ($ctx['allowed_company_ids'] ?? null) === [24]))->toBeTrue();

    $fresh = Submission::withoutTenancy()->find($this->request->id);
    expect($fresh->status->value)->toBe('sent')
        ->and($fresh->odoo_model)->toBe('purchase.order')
        ->and($fresh->odoo_name)->toBe('P00001');
});

it('leaves an internal note on the RFQ with who asked, who approved, and the staff note', function () {
    pushRequest($this->request);

    $message = array_values($this->odoo->records['mail.message'])[0];
    expect($message)->toMatchArray(['model' => 'purchase.order', 'res_id' => 1, 'subtype_xmlid' => 'mail.mt_note', 'body_is_html' => true])
        ->and($message['body'])->toContain('APP:'.$this->request->id)
        ->toContain('Dewi')
        ->toContain('15/11/2026 10.20 WIB')
        ->toContain('16/11/2026')
        ->toContain('Rina')
        ->toContain('Untuk acara Sabtu');
});

it('does not create a second RFQ or note when a retry finds its own', function () {
    $writer = app(PurchaseRequestWriter::class);

    app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($writer) {
        $first = $writer->write($this->request->fresh(), $this->odoo);
        $again = $writer->write($this->request->fresh(), $this->odoo);
        expect($again->id)->toBe($first->id);
    });

    expect($this->odoo->records['purchase.order'])->toHaveCount(1)
        ->and($this->odoo->records['mail.message'])->toHaveCount(1);
});

it('adds the note on a retry when the first attempt stopped after creating the RFQ', function () {
    $writer = app(PurchaseRequestWriter::class);
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $writer->write($this->request->fresh(), $this->odoo));
    $this->odoo->records['mail.message'] = [];

    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => $writer->write($this->request->fresh(), $this->odoo));

    expect($this->odoo->records['purchase.order'])->toHaveCount(1)
        ->and($this->odoo->records['mail.message'])->toHaveCount(1);
});

it('refuses a request that has not been given a supplier', function () {
    $this->request->forceFill(['payload' => [...$this->request->payload, 'odoo_partner_id' => null]])->save();

    expect(fn () => pushRequest($this->request))->toThrow(OdooException::class, 'supplier');
    expect($this->odoo->records['purchase.order'] ?? [])->toBeEmpty();
});
