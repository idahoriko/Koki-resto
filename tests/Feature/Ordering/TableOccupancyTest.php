<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Models\TableSession;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use Illuminate\Support\Facades\Queue;

// A table is taken from its first confirmed order until every bill is paid, the guests move, or the manager unlocks
// it. Orders at a taken table join the table's bill unless the waiter splits them; each bill is its own Odoo order.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['pos.session'] = [5 => ['id' => 5, 'config_id' => [1, 'POS OBONK SOLO'], 'state' => 'opened']];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true, 'odoo_pos_config_id' => 1,
        'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->waiter = makeStaff($this->t, '2468', ['name' => 'Rina', 'role' => 'kitchen']);
    $this->lead = makeStaff($this->t, '9753', ['name' => 'Bayu', 'role' => 'lead']);
    $steaks = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $this->fries = makeMenuItem($this->t, ['menu_category_id' => $steaks->id, 'odoo_product_id' => 756, 'name' => 'French Fries',
        'price' => 20000, 'display_price' => 22000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5, 'odoo_table_id' => 6]);
    $this->other = makeDiningTable($this->t, ['number' => 7, 'odoo_table_id' => 8]);
    [, $this->token] = makeDevice($this->t, 'station');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '2468']);
});

function occupancyOrder($test, DiningTable $table, string $phone = '6281200000001'): GuestOrder
{
    $order = makeGuestOrder($test->t, $table, [['item_id' => $test->fries->id, 'qty' => 1]]);
    $order->forceFill(['customer_phone' => $phone, 'customer_name' => "Tamu {$phone}"])->save();

    return $order;
}

function occupancyConfirm($test, GuestOrder $order, array $extra = [])
{
    return $test->withCookie(config('staff.device_cookie'), $test->token)->post("/staf/pesanan/{$order->id}/konfirmasi", $extra);
}

function occupancyBillOut($test, GuestOrder $order): void
{
    $ids = GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->pluck('id')->all();
    [, $kitchen] = makeDevice($test->t, 'kitchen');
    $test->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/masuk', ['staff_member_id' => $test->waiter->id, 'pin' => '2468']);
    $test->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/layar/dapur/keluar', ['line_ids' => $ids]);
    $test->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/siap-saji/antar', ['line_ids' => $ids]);
    $submission = Submission::withoutTenancy()->where('type', 'table_bill')->latest('id')->firstOrFail();
    app()->call([new PushSubmissionToOdoo($submission->id), 'handle']);
    // Back on the service station.
    $test->withCookie(config('staff.device_cookie'), $test->token)->post('/staf/masuk', ['staff_member_id' => $test->waiter->id, 'pin' => '2468']);
}

function occupancyFresh(GuestOrder $order): GuestOrder
{
    return GuestOrder::withoutTenancy()->with('bill.session')->find($order->id);
}

it('takes the table at the first confirmed order and puts other guests at the table on the same bill', function () {
    $first = occupancyOrder($this, $this->table);
    $second = occupancyOrder($this, $this->table, '6281200000002');

    occupancyConfirm($this, $first)->assertSessionHasNoErrors();
    occupancyConfirm($this, $second)->assertSessionHasNoErrors();

    $first = occupancyFresh($first);
    $second = occupancyFresh($second);
    expect($first->id)->not->toBe($second->id)
        ->and($first->table_bill_id)->toBe($second->table_bill_id)
        ->and($first->bill->number)->toBe(1)
        ->and($first->bill->session->closed_at)->toBeNull()
        ->and(TableSession::withoutTenancy()->count())->toBe(1);
});

it('splits guests paying apart onto their own bill, a separate order in the Odoo cashier at the same table', function () {
    $first = occupancyOrder($this, $this->table);
    $second = occupancyOrder($this, $this->table, '6281200000002');
    occupancyConfirm($this, $first);
    occupancyBillOut($this, $first);

    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->where('waiting.0.id', $second->id)->has('waiting.0.bills', 1)->where('waiting.0.bills.0.label', 'Tagihan 1'));

    occupancyConfirm($this, $second, ['bill' => 'pisah'])->assertSessionHasNoErrors();
    occupancyBillOut($this, $second);

    $first = occupancyFresh($first);
    $second = occupancyFresh($second);
    expect($second->bill->number)->toBe(2)->and($second->bill->table_session_id)->toBe($first->bill->table_session_id);

    $orders = collect($this->odoo->records['pos.order'])->values();
    expect($orders)->toHaveCount(2)
        ->and($orders->pluck('table_id')->all())->toBe([6, 6])
        ->and($orders->pluck('uuid')->all())->toBe([$first->bill->odoo_order_uuid, $second->bill->odoo_order_uuid]);
    expect(GuestOrderLine::withoutTenancy()->where('guest_order_id', $second->id)->sole()->odoo_order_id)->toBe($orders[1]['id']);
});

it('adds a later order to a split bill the waiter picks', function () {
    $first = occupancyOrder($this, $this->table);
    $second = occupancyOrder($this, $this->table, '6281200000002');
    $third = occupancyOrder($this, $this->table, '6281200000002');
    occupancyConfirm($this, $first);
    occupancyConfirm($this, $second, ['bill' => 'pisah']);

    occupancyConfirm($this, $third, ['bill' => (string) occupancyFresh($second)->table_bill_id])->assertSessionHasNoErrors();

    expect(occupancyFresh($third)->table_bill_id)->toBe(occupancyFresh($second)->table_bill_id);
});

it('frees the table once the cashier marks every bill paid', function () {
    $first = occupancyOrder($this, $this->table);
    $second = occupancyOrder($this, $this->table, '6281200000002');
    occupancyConfirm($this, $first);
    occupancyConfirm($this, $second, ['bill' => 'pisah']);
    [$one, $two] = [occupancyFresh($first)->bill, occupancyFresh($second)->bill];

    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/meja-terisi/tagihan/{$one->id}/lunas")
        ->assertSessionHas('notice', 'Meja 5 Tagihan 1 lunas.');
    expect($one->session->fresh()->closed_at)->toBeNull();

    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/meja-terisi/tagihan/{$two->id}/lunas")
        ->assertSessionHas('notice', 'Meja 5 lunas. Meja bisa dipakai tamu berikutnya.');
    $session = TableSession::withoutTenancy()->find($one->table_session_id);
    expect($session->closed_at)->not->toBeNull()->and($session->close_reason)->toBe('paid')->and($session->closed_by)->toBe($this->waiter->id);

    $next = occupancyOrder($this, $this->table, '6281200000003');
    occupancyConfirm($this, $next);
    expect(occupancyFresh($next)->bill->table_session_id)->not->toBe($session->id);
});

it('moves the guests to a free table with their bills, waiting orders, and their Odoo bill', function () {
    $first = occupancyOrder($this, $this->table);
    occupancyConfirm($this, $first);
    occupancyBillOut($this, $first);
    $waiting = occupancyOrder($this, $this->table, '6281200000002');
    $session = occupancyFresh($first)->bill->session;

    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/meja-terisi/{$session->id}/pindah", ['table_id' => $this->other->id])
        ->assertSessionHas('notice', 'Tamu Meja 5 pindah ke Meja 7.');

    expect($session->fresh())->closed_at->not->toBeNull()->close_reason->toBe('moved')
        ->and(occupancyFresh($first))->dining_table_id->toBe($this->other->id)->ordered_table_id->toBe($this->table->id)
        ->and(occupancyFresh($first)->bill->session->dining_table_id)->toBe($this->other->id)
        ->and(occupancyFresh($waiting)->dining_table_id)->toBe($this->other->id);

    // The guest's phone still finds the order from the QR they ordered with.
    $this->get("/m/{$this->table->qr_code}/pesanan/{$first->client_ref}")->assertOk();

    $move = Submission::withoutTenancy()->where('type', 'table_move')->sole();
    app()->call([new PushSubmissionToOdoo($move->id), 'handle']);
    expect(collect($this->odoo->records['pos.order'])->sole()['table_id'])->toBe(8);
});

it('does not move guests to a table in use', function () {
    occupancyConfirm($this, occupancyOrder($this, $this->table));
    $there = occupancyOrder($this, $this->other, '6281200000002');
    occupancyConfirm($this, $there);
    $session = TableSession::withoutTenancy()->where('dining_table_id', $this->table->id)->sole();

    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/meja-terisi/{$session->id}/pindah", ['table_id' => $this->other->id])
        ->assertSessionHasErrors('table');
    expect($session->fresh()->closed_at)->toBeNull();
});

it('moves only the bills picked; the table stays taken by the others', function () {
    $first = occupancyOrder($this, $this->table);
    $second = occupancyOrder($this, $this->table, '6281200000002');
    occupancyConfirm($this, $first);
    occupancyConfirm($this, $second, ['bill' => 'pisah']);
    $two = occupancyFresh($second)->bill;

    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/meja-terisi/{$two->table_session_id}/pindah",
        ['table_id' => $this->other->id, 'bill_ids' => [$two->id]])->assertSessionHasNoErrors();

    expect(occupancyFresh($first)->bill->session->closed_at)->toBeNull()
        ->and(occupancyFresh($first)->dining_table_id)->toBe($this->table->id)
        ->and(occupancyFresh($second))->dining_table_id->toBe($this->other->id)
        ->and(occupancyFresh($second)->bill)->number->toBe(1);
});

it('lets the outlet\'s manager unlock a table with their PIN', function () {
    occupancyConfirm($this, occupancyOrder($this, $this->table));
    $session = TableSession::withoutTenancy()->sole();
    $url = "/staf/meja-terisi/{$session->id}/buka";

    $this->withCookie(config('staff.device_cookie'), $this->token)->post($url, ['manager_id' => $this->lead->id, 'pin' => '0000', 'reason' => 'Bayar di kasir lama'])
        ->assertSessionHasErrors('pin');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post($url, ['manager_id' => $this->waiter->id, 'pin' => '2468', 'reason' => 'x'])
        ->assertSessionHasErrors('manager_id');
    expect($session->fresh()->closed_at)->toBeNull();

    $this->withCookie(config('staff.device_cookie'), $this->token)->post($url, ['manager_id' => $this->lead->id, 'pin' => '9753', 'reason' => 'Bayar di kasir lama'])
        ->assertSessionHasNoErrors();
    expect($session->fresh())->close_reason->toBe('unlocked')->approved_by->toBe($this->lead->id)->close_note->toBe('Bayar di kasir lama');
});

it('lists the tables in use with their bills on the service station', function () {
    occupancyConfirm($this, occupancyOrder($this, $this->table));

    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->has('occupied', 1)->where('occupied.0.table', 'Meja 5')
            ->where('occupied.0.bills.0.total', 22000)->where('occupied.0.bills.0.guests', ['Tamu 6281200000001'])
            ->where('freeTables', [['id' => $this->other->id, 'label' => 'Meja 7']]));
});
