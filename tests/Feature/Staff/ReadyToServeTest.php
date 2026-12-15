<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Ordering\DecideGuestOrder;
use App\Submissions\SubmissionStatus;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;

// "Siap saji": dishes out of the kitchen and bar wait here, per table, oldest first, until a waiter takes them to the
// table and taps "Diantar". Only then do they reach the cashier: the cashier's recap for orders billed by hand, or the
// table's bill in the Odoo cashier.

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true, 'odoo_pos_config_id' => 1, 'bills_to_odoo' => true])->save();
    $this->cook = makeStaff($this->t, '2468', ['name' => 'Dewi', 'role' => 'kitchen']);
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    $steaks = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $drinks = makeMenuCategory($this->t, ['name' => 'Minuman', 'station' => 'bar', 'sequence' => 3]);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $steaks->id]);
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => $drinks->id, 'odoo_product_id' => 106, 'name' => 'Teh Manis Es',
        'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $this->order = serveOrder($this, $this->table, [
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 20], 'note' => 'saus dipisah'],
        ['item_id' => $this->tea->id, 'qty' => 3],
    ]);

    [, $this->kitchen] = makeDevice($this->t, 'kitchen');
    [, $this->phone] = makeDevice($this->t, 'phone');
});

function serveOrder($test, $table, array $lines): GuestOrder
{
    $order = makeGuestOrder($test->t, $table, $lines);
    app(CurrentTenant::class)->run($test->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($order, $test->waiter, []));

    return $order->fresh();
}

function serveLine(string $name): GuestOrderLine
{
    return GuestOrderLine::withoutTenancy()->where('name', $name)->latest('id')->firstOrFail();
}

/** The kitchen or bar marks dishes out (signed in again: another device's sign-in replaces the test's session). */
function dishesOut($test, array $names, string $station = 'dapur'): void
{
    $test->withCookie(config('staff.device_cookie'), $test->kitchen)->post('/staf/masuk', ['staff_member_id' => $test->cook->id, 'pin' => '2468']);
    $test->withCookie(config('staff.device_cookie'), $test->kitchen)
        ->post("/staf/layar/{$station}/keluar", ['line_ids' => array_map(fn ($n) => serveLine($n)->id, $names)]);
}

/** The waiter's phone, signed in. */
function asWaiter($test)
{
    $test->withCookie(config('staff.device_cookie'), $test->phone)->post('/staf/masuk', ['staff_member_id' => $test->waiter->id, 'pin' => '1357']);

    return $test->withCookie(config('staff.device_cookie'), $test->phone);
}

function serveDishes($test, array $names)
{
    return asWaiter($test)->post('/staf/siap-saji/antar', ['line_ids' => array_map(fn ($n) => serveLine($n)->id, $names)]);
}

it('lists dishes out of the kitchen and bar per table, oldest first, until they are served', function () {
    $this->travel(1)->minutes();
    $later = serveOrder($this, makeDiningTable($this->t, ['number' => 7]), [['item_id' => $this->tea->id, 'qty' => 1]]);
    dishesOut($this, ['Sirloin Wagyu']);
    $this->travel(2)->minutes();
    $laterTea = GuestOrderLine::withoutTenancy()->where('guest_order_id', $later->id)->sole();
    $this->withCookie(config('staff.device_cookie'), $this->kitchen)->post('/staf/layar/bar/keluar', ['line_ids' => [$laterTea->id]]);
    // A second order at table 5 joins the same table on the screen.
    $this->travel(1)->minutes();
    $again = serveOrder($this, $this->table, [['item_id' => $this->tea->id, 'qty' => 2]]);
    $this->withCookie(config('staff.device_cookie'), $this->kitchen)->post('/staf/layar/bar/keluar', [
        'line_ids' => [GuestOrderLine::withoutTenancy()->where('guest_order_id', $again->id)->value('id')],
    ]);

    asWaiter($this)->get('/staf/siap-saji')->assertOk()->assertInertia(fn ($page) => $page
        ->component('staf/SiapSaji')
        ->where('title', 'Siap saji')
        ->has('tickets', 2)
        ->where('tickets.0.table', 'Meja 5')
        ->has('tickets.0.lines', 2)
        ->where('tickets.0.lines.0', fn ($l) => $l['id'] === serveLine('Sirloin Wagyu')->id && $l['name'] === 'Sirloin Wagyu' && $l['qty'] === 2
            && $l['options'] === ['Medium', 'Mushroom'] && $l['note'] === 'saus dipisah' && $l['station'] === 'Dapur')
        ->where('tickets.0.lines.1.name', 'Teh Manis Es')
        ->where('tickets.0.lines.1.qty', 2)
        ->where('tickets.1.table', 'Meja 7')
        ->has('done', 0));
});

it('opens a pass screen on Siap saji after the PIN', function () {
    [, $pass] = makeDevice($this->t, 'pass');

    $this->withCookie(config('staff.device_cookie'), $pass)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357'])
        ->assertRedirect('/staf/siap-saji');
});

it('marks dishes served and records who and when', function () {
    dishesOut($this, ['Sirloin Wagyu']);

    serveDishes($this, ['Sirloin Wagyu'])->assertSessionHas('notice', 'Meja 5: 2× Sirloin Wagyu diantar.');

    expect(serveLine('Sirloin Wagyu'))->served_at->not->toBeNull()->served_by->toBe($this->waiter->id)
        ->and(serveLine('Teh Manis Es')->served_at)->toBeNull();
    asWaiter($this)->get('/staf/siap-saji')->assertInertia(fn ($page) => $page
        ->has('tickets', 0)
        ->has('done', 1)
        ->where('done.0.table', 'Meja 5')
        ->where('done.0.lines.0', ['id' => serveLine('Sirloin Wagyu')->id, 'name' => 'Sirloin Wagyu', 'qty' => 2]));
});

it('does not serve dishes not out yet, cancelled, of another outlet, or of an order not confirmed', function () {
    $waiting = makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 7]), [['item_id' => $this->tea->id, 'qty' => 1]]);
    $waitingLine = GuestOrderLine::withoutTenancy()->where('guest_order_id', $waiting->id)->sole();
    GuestOrderLine::withoutTenancy()->whereKey($waitingLine->id)->update(['prepared_at' => now()]);
    $other = makeTenant('Lain');
    $otherOrder = makeGuestOrder($other, makeDiningTable($other), [['item_id' => makeMenuItem($other, ['options' => []])->id, 'qty' => 1]]);
    $otherLine = GuestOrderLine::withoutTenancy()->where('guest_order_id', $otherOrder->id)->sole();
    GuestOrderLine::withoutTenancy()->whereKey($otherLine->id)->update(['prepared_at' => now()]);

    asWaiter($this)->post('/staf/siap-saji/antar', ['line_ids' => [serveLine('Teh Manis Es')->id, $waitingLine->id, $otherLine->id]])
        ->assertSessionHas('notice', 'Menu itu sudah diantar, belum keluar, atau bukan untuk outlet ini.');

    expect(GuestOrderLine::withoutTenancy()->whereNotNull('served_at')->count())->toBe(0);
});

it('puts a dish back on the screen after a wrong tap, for a while', function () {
    dishesOut($this, ['Sirloin Wagyu']);
    dishesOut($this, ['Teh Manis Es'], 'bar');
    serveDishes($this, ['Sirloin Wagyu', 'Teh Manis Es']);

    asWaiter($this)->post('/staf/siap-saji/kembalikan', ['line_ids' => [serveLine('Sirloin Wagyu')->id]])
        ->assertSessionHas('notice', 'Meja 5: 2× Sirloin Wagyu kembali ke Siap saji.');
    expect(serveLine('Sirloin Wagyu'))->served_at->toBeNull()->served_by->toBeNull();

    $this->travel(31)->minutes();
    asWaiter($this)->post('/staf/siap-saji/kembalikan', ['line_ids' => [serveLine('Teh Manis Es')->id]])
        ->assertSessionHas('notice', 'Menu itu sudah terlalu lama diantar untuk dikembalikan.');
    expect(serveLine('Teh Manis Es')->served_at)->not->toBeNull();
});

it('keeps the kitchen from putting back a dish already served', function () {
    dishesOut($this, ['Sirloin Wagyu']);
    serveDishes($this, ['Sirloin Wagyu']);

    $this->withCookie(config('staff.device_cookie'), $this->kitchen)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468']);
    $this->withCookie(config('staff.device_cookie'), $this->kitchen)->get('/staf/layar/dapur')
        ->assertInertia(fn ($page) => $page->where('done.0.served', true));
    $this->withCookie(config('staff.device_cookie'), $this->kitchen)->post('/staf/layar/dapur/kembalikan', ['line_ids' => [serveLine('Sirloin Wagyu')->id]])
        ->assertSessionHas('notice', 'Menu itu sudah diantar ke meja. Kembalikan dulu di layar Siap saji.');

    expect(serveLine('Sirloin Wagyu')->prepared_at)->not->toBeNull();
});

it('asks for the PIN first', function () {
    dishesOut($this, ['Sirloin Wagyu']);
    [, $fresh] = makeDevice($this->t, 'phone');

    $this->withCookie(config('staff.device_cookie'), $fresh)->get('/staf/siap-saji')->assertRedirect('/staf');
    $this->withCookie(config('staff.device_cookie'), $fresh)->post('/staf/siap-saji/antar', ['line_ids' => [serveLine('Sirloin Wagyu')->id]])
        ->assertRedirect('/staf');

    expect(serveLine('Sirloin Wagyu')->served_at)->toBeNull();
});

it('shows Siap saji on the staff home screen and the service station, with the dishes waiting', function () {
    asWaiter($this)->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('ready', ['open' => true, 'dishes' => 0]));

    dishesOut($this, ['Sirloin Wagyu']);
    // Portions, as on the Siap saji screen.
    asWaiter($this)->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('ready', ['open' => true, 'dishes' => 2]));

    [, $station] = makeDevice($this->t, 'station');
    $this->withCookie(config('staff.device_cookie'), $station)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357']);
    $this->withCookie(config('staff.device_cookie'), $station)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->where('readyCount', 2)->where('recent.0.served', 0)->where('recent.0.out', 1));
});

it('tells the guest which dishes were served', function () {
    dishesOut($this, ['Sirloin Wagyu']);
    serveDishes($this, ['Sirloin Wagyu']);

    $this->get("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}")
        ->assertInertia(fn ($page) => $page->where('order.lines.0.served', true)->where('order.lines.1.served', false));
});

describe('the Odoo cashier', function () {
    it('puts dishes on the table bill once served, not once out', function () {
        dishesOut($this, ['Sirloin Wagyu']);
        expect(Submission::withoutTenancy()->count())->toBe(0);

        serveDishes($this, ['Sirloin Wagyu']);

        $bill = Submission::withoutTenancy()->sole();
        expect($bill->type->value)->toBe('table_bill')
            ->and($bill->staff_member_id)->toBe($this->waiter->id)
            ->and($bill->payload)->toMatchArray(['table' => 'Meja 5', 'summary' => '2× Sirloin Wagyu', 'line_ids' => [serveLine('Sirloin Wagyu')->id]])
            ->and(serveLine('Sirloin Wagyu')->bill_submission_id)->toBe($bill->id);
        Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $bill->id && $job->delay !== null);
    });

    it('cancels the table bill when a dish is put back before it is sent', function () {
        dishesOut($this, ['Sirloin Wagyu']);
        serveDishes($this, ['Sirloin Wagyu']);
        $bill = Submission::withoutTenancy()->sole();

        asWaiter($this)->post('/staf/siap-saji/kembalikan', ['line_ids' => [serveLine('Sirloin Wagyu')->id]]);

        expect(serveLine('Sirloin Wagyu'))->served_at->toBeNull()->bill_submission_id->toBeNull()
            ->and(Submission::withoutTenancy()->find($bill->id)->status)->toBe(SubmissionStatus::Rejected);
    });

    it('keeps a dish served once it is on the bill', function () {
        dishesOut($this, ['Sirloin Wagyu']);
        serveDishes($this, ['Sirloin Wagyu']);
        GuestOrderLine::withoutTenancy()->whereKey(serveLine('Sirloin Wagyu')->id)->update(['billed_at' => now()]);

        asWaiter($this)->post('/staf/siap-saji/kembalikan', ['line_ids' => [serveLine('Sirloin Wagyu')->id]])
            ->assertSessionHas('notice', 'Menu itu sudah masuk kasir. Hapus dari tagihan di kasir bila perlu.');
        asWaiter($this)->get('/staf/siap-saji')->assertInertia(fn ($page) => $page->where('done.0.locked', 'Masuk tagihan'));

        expect(serveLine('Sirloin Wagyu')->served_at)->not->toBeNull();
    });

    it('cancels a dish out but not served with the manager\'s PIN, without touching Odoo', function () {
        $manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
        dishesOut($this, ['Sirloin Wagyu']);
        [, $station] = makeDevice($this->t, 'station');
        $this->withCookie(config('staff.device_cookie'), $station)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357']);

        $this->withCookie(config('staff.device_cookie'), $station)->post('/staf/pesanan/baris/'.serveLine('Sirloin Wagyu')->id.'/batal-kasir', [
            'qty' => 2, 'reason' => 'Komplain rasa', 'manager_id' => $manager->id, 'pin' => '9090',
        ])->assertSessionHas('notice', 'Meja 5: 2× Sirloin Wagyu dibatalkan dari tagihan, disetujui Budi.');

        expect(serveLine('Sirloin Wagyu'))->qty->toBe(0)->cancelled_at->not->toBeNull()
            ->and(Submission::withoutTenancy()->count())->toBe(0);
        asWaiter($this)->get('/staf/siap-saji')->assertInertia(fn ($page) => $page->has('tickets', 0));
    });
});

describe('the cashier\'s recap', function () {
    beforeEach(function () {
        $this->t['outlet']->forceFill(['bills_to_odoo' => false])->save();
        $this->manual = serveOrder($this, makeDiningTable($this->t, ['number' => 8]), [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [16, 19]]]);
        [, $this->cashier] = makeDevice($this->t, 'cashier');
    });

    function recapNow($test)
    {
        $test->withCookie(config('staff.device_cookie'), $test->cashier)->post('/staf/masuk', ['staff_member_id' => $test->waiter->id, 'pin' => '1357']);

        return $test->withCookie(config('staff.device_cookie'), $test->cashier)->get('/staf/kasir');
    }

    it('shows a dish to the cashier only once it is served', function () {
        $line = GuestOrderLine::withoutTenancy()->where('guest_order_id', $this->manual->id)->sole();
        recapNow($this)->assertInertia(fn ($page) => $page->has('tables', 0));

        $this->withCookie(config('staff.device_cookie'), $this->kitchen)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468']);
        $this->withCookie(config('staff.device_cookie'), $this->kitchen)->post('/staf/layar/dapur/keluar', ['line_ids' => [$line->id]]);
        recapNow($this)->assertInertia(fn ($page) => $page->has('tables', 0));
        asWaiter($this)->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('cashier.tables', 0));

        asWaiter($this)->post('/staf/siap-saji/antar', ['line_ids' => [$line->id]]);
        recapNow($this)->assertInertia(fn ($page) => $page
            ->has('tables', 1)
            ->where('tables.0.table', 'Meja 8')
            ->where('tables.0.lines.0', fn ($l) => $l['id'] === $line->id && $l['enter'] === 1 && is_string($l['served'])));
        asWaiter($this)->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('cashier.tables', 1));
        // Billed by hand: nothing goes to Odoo.
        expect(Submission::withoutTenancy()->count())->toBe(0);
    });

    it('keeps a served dish put back off the recap, and a dish entered at the cashier served', function () {
        $line = GuestOrderLine::withoutTenancy()->where('guest_order_id', $this->manual->id)->sole();
        GuestOrderLine::withoutTenancy()->whereKey($line->id)->update(['prepared_at' => now()]);
        asWaiter($this)->post('/staf/siap-saji/antar', ['line_ids' => [$line->id]]);
        asWaiter($this)->post('/staf/siap-saji/kembalikan', ['line_ids' => [$line->id]]);
        recapNow($this)->assertInertia(fn ($page) => $page->has('tables', 0));

        asWaiter($this)->post('/staf/siap-saji/antar', ['line_ids' => [$line->id]]);
        recapNow($this)->assertInertia(fn ($page) => $page->has('tables', 1));
        $this->withCookie(config('staff.device_cookie'), $this->cashier)->post('/staf/kasir/catat', ['lines' => [['id' => $line->id, 'qty' => 1]]]);
        asWaiter($this)->post('/staf/siap-saji/kembalikan', ['line_ids' => [$line->id]])
            ->assertSessionHas('notice', 'Menu itu sudah masuk kasir. Hapus dari tagihan di kasir bila perlu.');
        expect($line->fresh()->served_at)->not->toBeNull();
    });

    it('still asks the cashier to remove portions cancelled from a dish entered before it was served', function () {
        // Entered at the cashier before this screen existed, still in the kitchen: a cancellation must reach the cashier.
        $line = GuestOrderLine::withoutTenancy()->where('guest_order_id', $this->manual->id)->sole();
        GuestOrderLine::withoutTenancy()->whereKey($line->id)->update(['cashier_qty' => 1, 'cashier_entered_at' => now()]);
        $this->withCookie(config('staff.device_cookie'), $this->kitchen)->post('/staf/masuk', ['staff_member_id' => $this->cook->id, 'pin' => '2468']);
        $this->withCookie(config('staff.device_cookie'), $this->kitchen)->post('/staf/layar/dapur/batal', ['line_id' => $line->id, 'qty' => 1, 'reason' => 'Bahan habis']);

        recapNow($this)->assertInertia(fn ($page) => $page->has('tables', 1)
            ->where('tables.0.lines.0', fn ($l) => $l['enter'] === 0 && $l['remove'] === 1 && $l['served'] === null));
    });
});
