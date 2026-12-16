<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\CheckTableBills;
use App\Ordering\DecideGuestOrder;
use App\Submissions\SubmissionStatus;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;

// A dish already on the table's bill is cancelled only with the PIN of the outlet's manager (staff role lead): the
// app removes it from the Odoo bill and leaves a note there. A dish deleted straight in the Odoo cashier is found by
// odoo:cek-tagihan and shows on the report as unapproved.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['pos.session'] = [5 => ['id' => 5, 'config_id' => [1, 'POS OBONK SOLO'], 'state' => 'opened']];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['qr_ordering' => true, 'odoo_pos_config_id' => 1, 'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    $this->manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    $this->cook = makeStaff($this->t, '2468', ['name' => 'Dewi', 'role' => 'kitchen']);
    $steaks = makeMenuCategory($this->t, ['station' => 'dapur']);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $steaks->id, 'odoo_product_id' => 754]);
    $this->fries = makeMenuItem($this->t, ['menu_category_id' => $steaks->id, 'odoo_product_id' => 756, 'name' => 'French Fries',
        'price' => 20000, 'display_price' => 22000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5, 'odoo_table_id' => 6]);
    $this->order = makeGuestOrder($this->t, $this->table, [
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 21]],
        ['item_id' => $this->fries->id, 'qty' => 1],
    ]);
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($this->order, $this->waiter, []));

    // Both dishes out of the kitchen and on the bill.
    [, $kitchen] = makeDevice($this->t, 'kitchen');
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468']);
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/layar/dapur/keluar', ['line_ids' => GuestOrderLine::withoutTenancy()->pluck('id')->all()]);
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/siap-saji/antar', ['line_ids' => GuestOrderLine::withoutTenancy()->pluck('id')->all()]);
    app()->call([new PushSubmissionToOdoo(Submission::withoutTenancy()->sole()->id), 'handle']);

    [, $this->token] = makeDevice($this->t, 'station');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357']);
    $this->void = fn (array $data = []) => $this->withCookie(config('staff.device_cookie'), $this->token)
        ->post('/staf/pesanan/baris/'.voidLine('Sirloin Wagyu')->id.'/batal-kasir', [
            'qty' => 1, 'reason' => 'Komplain rasa', 'manager_id' => $this->manager->id, 'pin' => '9090', ...$data,
        ]);
});

function voidLine(string $name): GuestOrderLine
{
    return GuestOrderLine::withoutTenancy()->where('name', $name)->sole();
}

function pushVoid(): Submission
{
    $void = Submission::withoutTenancy()->where('type', 'table_bill_void')->latest('created_at')->firstOrFail();
    app()->call([new PushSubmissionToOdoo($void->id), 'handle']);

    return $void->fresh();
}

it('offers the dishes on the bill and the outlet\'s managers', function () {
    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->where('managers', [['id' => $this->manager->id, 'name' => 'Budi']])
            ->where('recent.0.billed.0', ['id' => voidLine('Sirloin Wagyu')->id, 'name' => 'Sirloin Wagyu', 'qty' => 2, 'kitchen' => false]));
});

it('cancels portions on the bill with the manager\'s PIN and records who asked and who approved', function () {
    ($this->void)()->assertSessionHas('notice', 'Meja 5: 1× Sirloin Wagyu dibatalkan dari tagihan, disetujui Budi.');

    expect(voidLine('Sirloin Wagyu')->qty)->toBe(1)
        ->and((float) GuestOrder::withoutTenancy()->find($this->order->id)->total)->toBe(202400.0 + 22000.0);
    $c = GuestOrderCancellation::withoutTenancy()->sole();
    expect($c->only('stage', 'qty', 'reason', 'cancelled_by', 'approved_by'))
        ->toBe(['stage' => 'kasir', 'qty' => 1, 'reason' => 'Komplain rasa', 'cancelled_by' => $this->waiter->id, 'approved_by' => $this->manager->id])
        ->and($c->submission_id)->not->toBeNull();
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $c->submission_id && $job->delay === null);
});

it('lowers the dish on the Odoo bill and leaves a note there', function () {
    ($this->void)();
    $void = pushVoid();

    $line = $this->odoo->records['pos.order.line'][voidLine('Sirloin Wagyu')->odoo_line_id];
    expect($line)->toMatchArray(['qty' => 1, 'price_subtotal' => 184000.0, 'price_subtotal_incl' => 202400.0])
        ->and(collect($this->odoo->records['pos.order'])->sole())->toMatchArray(['amount_total' => 224400.0, 'amount_tax' => 20400.0])
        ->and($void->status)->toBe(SubmissionStatus::Sent);
    $note = collect($this->odoo->records['mail.message'])->sole();
    expect($note['model'])->toBe('pos.order')
        ->and($note['body'])->toBe("Dibatalkan dari aplikasi KOKI Resto: 1× Sirloin Wagyu · Komplain rasa · diminta Rina · disetujui Budi (manager) (APP:{$void->id})");

    // A retry changes nothing and posts no second note.
    $void->forceFill(['status' => SubmissionStatus::Failed])->save();
    app()->call([new PushSubmissionToOdoo($void->id), 'handle']);
    expect($this->odoo->records['mail.message'])->toHaveCount(1)
        ->and($this->odoo->records['pos.order.line'][voidLine('Sirloin Wagyu')->odoo_line_id]['qty'])->toBe(1);
});

it('deletes the dish from the Odoo bill when every portion is cancelled', function () {
    ($this->void)(['qty' => 2]);
    pushVoid();

    expect($this->odoo->records['pos.order.line'])->toHaveCount(1)
        ->and(collect($this->odoo->records['pos.order'])->sole()['amount_total'])->toBe(22000.0)
        ->and(voidLine('Sirloin Wagyu'))->qty->toBe(0)->cancelled_at->not->toBeNull();
});

it('fails visibly when the bill was already paid', function () {
    ($this->void)();
    $orderId = voidLine('Sirloin Wagyu')->odoo_order_id;
    $this->odoo->records['pos.order'][$orderId]['state'] = 'paid';

    expect(fn () => pushVoid())->toThrow(OdooException::class, 'sudah dibayar; batalkan lewat refund di kasir');
});

it('needs the right manager PIN', function (array $data, string $field) {
    ($this->void)($data)->assertSessionHasErrors($field);

    expect(voidLine('Sirloin Wagyu')->qty)->toBe(2)
        ->and(GuestOrderCancellation::withoutTenancy()->count())->toBe(0);
})->with([
    'wrong PIN' => [['pin' => '0000'], 'pin'],
    'not a manager' => [['manager_id' => 0], 'manager_id'],
    'no reason' => [['reason' => ''], 'reason'],
]);

it('accepts only a manager of the outlet, not the waiter themself', function () {
    ($this->void)(['manager_id' => $this->waiter->id, 'pin' => '1357'])->assertSessionHasErrors('manager_id');
});

it('slows down guessing the manager\'s PIN', function () {
    foreach (range(1, 5) as $i) {
        ($this->void)(['pin' => '000'.$i]);
    }

    ($this->void)()->assertSessionHasErrors('pin');
    expect(GuestOrderCancellation::withoutTenancy()->count())->toBe(0);
});

it('cancels only dishes already on the bill and of this outlet', function () {
    GuestOrderLine::withoutTenancy()->where('name', 'French Fries')->update(['billed_at' => null]);

    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/pesanan/baris/'.voidLine('French Fries')->id.'/batal-kasir', [
        'qty' => 1, 'reason' => 'Tamu batal', 'manager_id' => $this->manager->id, 'pin' => '9090',
    ])->assertSessionHas('notice', 'Menu itu belum masuk tagihan kasir, atau sudah dibatalkan.');

    $other = makeTenant('Lain');
    $otherOrder = makeGuestOrder($other, makeDiningTable($other), [['item_id' => makeMenuItem($other, ['options' => []])->id, 'qty' => 1]]);
    $otherLine = GuestOrderLine::withoutTenancy()->where('guest_order_id', $otherOrder->id)->sole();
    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/pesanan/baris/{$otherLine->id}/batal-kasir", [
        'qty' => 1, 'reason' => 'Tamu batal', 'manager_id' => $this->manager->id, 'pin' => '9090',
    ])->assertNotFound();
});

describe('dishes changed straight in the Odoo cashier', function () {
    function checkBills($test): int
    {
        return app(CurrentTenant::class)->run($test->t['tenant']->id, fn () => app(CheckTableBills::class)->forTenant());
    }

    it('records a dish deleted in the Odoo cashier as an unapproved cancellation', function () {
        unset($this->odoo->records['pos.order.line'][voidLine('French Fries')->odoo_line_id]);

        expect(checkBills($this))->toBe(1);

        $c = GuestOrderCancellation::withoutTenancy()->sole();
        expect($c->only('stage', 'name', 'qty', 'reason', 'approved_by'))->toBe(['stage' => 'kasir_odoo', 'name' => 'French Fries', 'qty' => 1,
            'reason' => 'Dihapus langsung di kasir (tanpa persetujuan)', 'approved_by' => null])
            ->and(voidLine('French Fries')->cancelled_at)->not->toBeNull();
        expect(checkBills($this))->toBe(0);
    });

    it('records portions lowered in the Odoo cashier', function () {
        $this->odoo->records['pos.order.line'][voidLine('Sirloin Wagyu')->odoo_line_id]['qty'] = 1.0;

        checkBills($this);

        expect(GuestOrderCancellation::withoutTenancy()->sole()->only('qty', 'reason'))->toBe(['qty' => 1, 'reason' => 'Dikurangi langsung di kasir (tanpa persetujuan)'])
            ->and(voidLine('Sirloin Wagyu')->qty)->toBe(1);
    });

    it('still reads a bill written in the company the outlet sold from before its cashier moved', function () {
        // Obonk Solo's cashier moved from POS OBONK SOLO (34) to OBONK SOLO (30) on 9 Dec 2026; bills already sent stay in 34.
        $this->odoo->records['res.company'] = [30 => ['id' => 30, 'name' => 'OBONK SOLO'], 34 => ['id' => 34, 'name' => 'POS OBONK SOLO (tidak dipakai)']];
        foreach ($this->odoo->records['pos.order.line'] as $id => $line) {
            $this->odoo->records['pos.order.line'][$id]['company_id'] = [34, 'POS OBONK SOLO'];
        }
        $this->t['outlet']->forceFill(['odoo_pos_company_id' => null])->save();

        expect(checkBills($this))->toBe(0)
            ->and(GuestOrderCancellation::withoutTenancy()->count())->toBe(0);

        unset($this->odoo->records['pos.order.line'][voidLine('French Fries')->odoo_line_id]);
        expect(checkBills($this))->toBe(1);
    });

    it('does not count an approved cancellation still on its way to Odoo, nor after it arrived', function () {
        ($this->void)();
        $this->odoo->records['pos.order.line'][voidLine('Sirloin Wagyu')->odoo_line_id]['qty'] = 1.0;
        expect(checkBills($this))->toBe(0);

        $this->odoo->records['pos.order.line'][voidLine('Sirloin Wagyu')->odoo_line_id]['qty'] = 2.0;
        pushVoid();
        expect(checkBills($this))->toBe(0)
            ->and(GuestOrderCancellation::withoutTenancy()->count())->toBe(1);
    });
});
