<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Ordering\DecideGuestOrder;
use App\Submissions\SubmissionStatus;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;

// POS phase P5: dishes marked out at the kitchen or bar go on the table's bill in the outlet's Odoo POS cashier,
// through pos.order.sync_from_ui. One bill per table: the cashier keeps billing and taking payment in Odoo.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['pos.session'] = [5 => ['id' => 5, 'config_id' => [1, 'POS OBONK SOLO'], 'state' => 'opened']];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true, 'odoo_pos_config_id' => 1,
        'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->cook = makeStaff($this->t, '2468', ['name' => 'Dewi', 'role' => 'kitchen']);
    $steaks = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    // Sirloin Wagyu: Rp179.000 before tax, PB1 10% on top; Black Pepper (21) +5.000.
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $steaks->id, 'odoo_product_id' => 754]);
    $this->fries = makeMenuItem($this->t, ['menu_category_id' => $steaks->id, 'odoo_product_id' => 756, 'name' => 'French Fries',
        'price' => 20000, 'display_price' => 22000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5, 'odoo_table_id' => 6]);
    $this->order = makeGuestOrder($this->t, $this->table, [
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 21], 'note' => 'saus dipisah'],
        ['item_id' => $this->fries->id, 'qty' => 1],
    ]);
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($this->order, $this->cook, []));
    [, $this->token] = makeDevice($this->t, 'kitchen');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468']);
});

function markOut($test, array $names): Submission
{
    $ids = GuestOrderLine::withoutTenancy()->whereIn('name', $names)->pluck('id')->all();
    $test->withCookie(config('staff.device_cookie'), $test->token)->post('/staf/layar/dapur/keluar', ['line_ids' => $ids]);
    // The table bill follows once a waiter serves the dishes (Siap saji).
    $test->withCookie(config('staff.device_cookie'), $test->token)->post('/staf/siap-saji/antar', ['line_ids' => $ids]);

    return Submission::withoutTenancy()->latest('created_at')->firstOrFail();
}

function sendBill(Submission $submission): void
{
    app()->call([new PushSubmissionToOdoo($submission->id), 'handle']);
}

function billLine(string $name): GuestOrderLine
{
    return GuestOrderLine::withoutTenancy()->where('name', $name)->sole();
}

it('queues the dishes served as a table bill, sent after a short wait', function () {
    $bill = markOut($this, ['Sirloin Wagyu']);

    expect($bill->type->value)->toBe('table_bill')
        ->and($bill->status)->toBe(SubmissionStatus::Pending)
        ->and($bill->staff_member_id)->toBe($this->cook->id)
        ->and($bill->payload)->toMatchArray(['table' => 'Meja 5', 'summary' => '2× Sirloin Wagyu'])
        ->and(billLine('Sirloin Wagyu')->bill_submission_id)->toBe($bill->id)
        ->and(billLine('French Fries')->bill_submission_id)->toBeNull();
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $bill->id && $job->delay !== null);
});

it('opens the table\'s bill in the cashier with the dish, its options, taxes, and note', function () {
    sendBill(markOut($this, ['Sirloin Wagyu']));

    $order = collect($this->odoo->records['pos.order'])->sole();
    expect($order)->toMatchArray(['session_id' => 5, 'state' => 'draft', 'table_id' => 6, 'amount_total' => 404800.0, 'amount_tax' => 36800.0,
        'amount_paid' => 0.0, 'amount_return' => 0.0]);
    $line = collect($this->odoo->records['pos.order.line'])->sole();
    expect($line)->toMatchArray([
        'product_id' => 754, 'qty' => 2, 'price_unit' => 184000.0, 'discount' => 0,
        'price_subtotal' => 368000.0, 'price_subtotal_incl' => 404800.0,
        'tax_ids' => [[6, 0, [23]]], 'attribute_value_ids' => [[6, 0, [17, 21]]],
        'full_product_name' => 'Sirloin Wagyu (Medium, Black Pepper)', 'uuid' => billLine('Sirloin Wagyu')->uuid, 'note' => 'saus dipisah',
        'order_id' => $order['id'],
    ]);
    $syncAt = array_search('sync_from_ui pos.order', $this->odoo->calls, true);
    expect($this->odoo->contexts[$syncAt])->toBe(['allowed_company_ids' => [34]]);

    $submission = Submission::withoutTenancy()->sole();
    expect($submission->status)->toBe(SubmissionStatus::Sent)
        ->and($submission->odoo_model)->toBe('pos.order')->and($submission->odoo_id)->toBe($order['id'])
        ->and(billLine('Sirloin Wagyu'))->billed_at->not->toBeNull()->odoo_order_id->toBe($order['id'])->odoo_line_id->toBe($line['id']);
});

it('bills under the cashier\'s fiscal position, with the taxes it puts in place', function () {
    $this->t['outlet']->forceFill(['odoo_fiscal_position_id' => 3])->save();
    $this->sirloin->forceFill(['taxes' => [['id' => 24, 'name' => 'PB1 dibebaskan 0%', 'amount' => 0, 'included' => false]]])->save();

    sendBill(markOut($this, ['Sirloin Wagyu']));

    expect(collect($this->odoo->records['pos.order'])->sole())->toMatchArray(['fiscal_position_id' => 3, 'amount_total' => 368000.0, 'amount_tax' => 0.0])
        ->and(collect($this->odoo->records['pos.order.line'])->sole())->toMatchArray(['tax_ids' => [[6, 0, [24]]], 'price_subtotal_incl' => 368000.0]);
});

it('bills without a fiscal position when the cashier has none', function () {
    sendBill(markOut($this, ['Sirloin Wagyu']));

    expect(collect($this->odoo->records['pos.order'])->sole())->not->toHaveKey('fiscal_position_id');
});

it('adds to the bill the cashier already has open for the table, keeping its lines in the total', function () {
    $this->odoo->records['pos.order'][40] = ['id' => 40, 'uuid' => 'kasir-meja-5', 'state' => 'draft', 'table_id' => [6, 'Meja 5'],
        'config_id' => [1, 'POS OBONK SOLO'], 'session_id' => [5, ''], 'amount_total' => 55000.0, 'amount_paid' => 0.0, 'amount_return' => 0.0];
    $this->odoo->records['pos.order.line'][90] = ['id' => 90, 'order_id' => [40, ''], 'uuid' => 'kasir-es-teh', 'product_id' => 759,
        'price_subtotal' => 50000.0, 'price_subtotal_incl' => 55000.0];

    sendBill(markOut($this, ['French Fries']));

    expect($this->odoo->records['pos.order'])->toHaveCount(1)
        ->and($this->odoo->records['pos.order'][40])->toMatchArray(['amount_total' => 77000.0, 'amount_tax' => 7000.0, 'state' => 'draft'])
        ->and(collect($this->odoo->records['pos.order.line'])->pluck('uuid')->all())->toBe(['kasir-es-teh', billLine('French Fries')->uuid])
        ->and(billLine('French Fries')->odoo_order_id)->toBe(40);
});

it('sends each dish once, even when its bill was already paid', function () {
    $bill = markOut($this, ['Sirloin Wagyu']);
    $this->odoo->records['pos.order'][41] = ['id' => 41, 'state' => 'paid', 'table_id' => 6, 'config_id' => 1];
    $this->odoo->records['pos.order.line'][91] = ['id' => 91, 'order_id' => [41, ''], 'uuid' => billLine('Sirloin Wagyu')->uuid];

    sendBill($bill);

    expect($this->odoo->calls)->not->toContain('sync_from_ui pos.order')
        ->and(billLine('Sirloin Wagyu'))->odoo_order_id->toBe(41)->odoo_line_id->toBe(91)
        ->and(Submission::withoutTenancy()->sole()->status)->toBe(SubmissionStatus::Sent);
});

it('waits for the cashier to open a session', function () {
    $this->odoo->records['pos.session'][5]['state'] = 'closed';
    $bill = markOut($this, ['Sirloin Wagyu']);

    expect(fn () => sendBill($bill))->toThrow(OdooException::class, 'Kasir Obonk Solo belum membuka sesi di Odoo. Buka sesi kasir, lalu kirim ulang.');

    expect(billLine('Sirloin Wagyu')->billed_at)->toBeNull()
        ->and($this->odoo->records['pos.order'] ?? [])->toBeEmpty();
});

it('shows a table bill that keeps failing in the back office, ready to send again', function () {
    $bill = markOut($this, ['Sirloin Wagyu']);
    (new PushSubmissionToOdoo($bill->id))->failed(new RuntimeException('Kasir Obonk Solo belum membuka sesi di Odoo.'));

    $this->actingAs($this->t['user'])->get('/dashboard')
        ->assertInertia(fn ($page) => $page->where('attention.0.kind', 'failed')->where('attention.0.title', 'Tagihan Meja 5 · 2× Sirloin Wagyu'));
});

it('puts a dish back on Siap saji before its bill is sent and cancels the bill', function () {
    $bill = markOut($this, ['Sirloin Wagyu']);

    $this->withCookie(config('staff.device_cookie'), $this->token)
        ->post('/staf/siap-saji/kembalikan', ['line_ids' => [billLine('Sirloin Wagyu')->id]])
        ->assertSessionHas('notice', 'Meja 5: 2× Sirloin Wagyu kembali ke Siap saji.');

    expect(billLine('Sirloin Wagyu'))->served_at->toBeNull()->bill_submission_id->toBeNull()
        ->and(Submission::withoutTenancy()->find($bill->id)->status)->toBe(SubmissionStatus::Rejected);
    sendBill($bill);
    expect($this->odoo->records['pos.order'] ?? [])->toBeEmpty();
});

it('keeps a dish on the bill once it is there', function () {
    sendBill(markOut($this, ['Sirloin Wagyu']));

    $this->withCookie(config('staff.device_cookie'), $this->token)
        ->post('/staf/siap-saji/kembalikan', ['line_ids' => [billLine('Sirloin Wagyu')->id]])
        ->assertSessionHas('notice', 'Menu itu sudah masuk kasir. Hapus dari tagihan di kasir bila perlu.');

    expect(billLine('Sirloin Wagyu')->served_at)->not->toBeNull();
    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/siap-saji')
        ->assertInertia(fn ($page) => $page->where('done.0.locked', 'Masuk tagihan'));
});

it('serves dishes without a bill at an outlet without an Odoo restaurant cashier', function () {
    $this->t['outlet']->forceFill(['odoo_pos_config_id' => null])->save();

    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/layar/dapur/keluar', ['line_ids' => [billLine('Sirloin Wagyu')->id]]);
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/siap-saji/antar', ['line_ids' => [billLine('Sirloin Wagyu')->id]]);

    expect(Submission::withoutTenancy()->count())->toBe(0)
        ->and(billLine('Sirloin Wagyu')->served_at)->not->toBeNull();
    Queue::assertNothingPushed();
});

it('computes the untaxed price of a cashier that includes tax in its prices', function () {
    $this->sirloin->update(['taxes' => [['id' => 2, 'name' => 'PB1 10% termasuk', 'amount' => 10, 'included' => true]]]);
    GuestOrderLine::withoutTenancy()->where('name', 'Sirloin Wagyu')->update(['price' => 220000]);

    sendBill(markOut($this, ['Sirloin Wagyu']));

    expect(collect($this->odoo->records['pos.order.line'])->sole())->toMatchArray(['price_unit' => 220000.0, 'price_subtotal' => 400000.0, 'price_subtotal_incl' => 440000.0]);
});
