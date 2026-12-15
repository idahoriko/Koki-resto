<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Models\TableSession;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;

// Take away: one QR at the cashier per outlet, made by back office. Guests order from it like from a table, at the
// outlet's prices; each order is its own bill (its own Odoo order, without a table) until the cashier marks it paid.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['pos.session'] = [5 => ['id' => 5, 'config_id' => [1, 'POS OBONK SOLO'], 'state' => 'opened']];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true, 'odoo_pos_config_id' => 1,
        'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->waiter = makeStaff($this->t, '2468', ['name' => 'Rina', 'role' => 'kitchen']);
    $steaks = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $this->fries = makeMenuItem($this->t, ['menu_category_id' => $steaks->id, 'odoo_product_id' => 756, 'name' => 'French Fries',
        'price' => 20000, 'display_price' => 22000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5, 'odoo_table_id' => 6]);

    $this->actingAs($this->t['user'])->post("/meja/{$this->t['outlet']->id}/take-away")->assertSessionHasNoErrors();
    $this->takeaway = DiningTable::withoutTenancy()->where('takeaway', true)->sole();
    auth()->logout();

    [, $this->token] = makeDevice($this->t, 'station');
    $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '2468']);
});

function takeawayOrder($test, string $name): GuestOrder
{
    $order = makeGuestOrder($test->t, $test->takeaway, [['item_id' => $test->fries->id, 'qty' => 1]]);
    $order->forceFill(['customer_name' => $name])->save();

    return $order;
}

function takeawayConfirm($test, GuestOrder $order, array $extra = [])
{
    return $test->withCookie(config('staff.device_cookie'), $test->token)->post("/staf/pesanan/{$order->id}/konfirmasi", $extra);
}

it('makes one take away QR per outlet, kept when asked again', function () {
    $this->actingAs($this->t['user'])->post("/meja/{$this->t['outlet']->id}/take-away");

    expect(DiningTable::withoutTenancy()->where('takeaway', true)->count())->toBe(1)
        ->and($this->takeaway)->active->toBeTrue()->odoo_table_id->toBeNull()
        ->and($this->takeaway->label())->toBe('Take Away');
    $this->actingAs($this->t['user'])->get("/meja?outlet={$this->t['outlet']->id}")
        ->assertInertia(fn ($page) => $page->where('tables', fn ($tables) => collect($tables)->contains(fn ($t) => $t['takeaway'] && $t['label'] === 'Take Away')));
});

it('takes guest orders from the take away QR at the outlet\'s prices', function () {
    $this->get("/m/{$this->takeaway->qr_code}")->assertOk()->assertInertia(fn ($page) => $page->where('table', 'Take Away'));

    $order = takeawayOrder($this, 'Budi');

    expect((float) $order->total)->toBe(22000.0)->and($order->dining_table_id)->toBe($this->takeaway->id);
});

it('keeps each take away order on its own bill, never taking a table', function () {
    $a = takeawayOrder($this, 'Budi');
    $b = takeawayOrder($this, 'Sari');
    takeawayConfirm($this, $a)->assertSessionHasNoErrors();

    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->where('waiting.0.table', 'Take Away · Sari')->has('waiting.0.bills', 0)
            ->where('freeTables', [['id' => $this->table->id, 'label' => 'Meja 5']]));

    takeawayConfirm($this, $b)->assertSessionHasNoErrors();
    $billA = GuestOrder::withoutTenancy()->find($a->id)->table_bill_id;
    $billB = GuestOrder::withoutTenancy()->find($b->id)->table_bill_id;
    expect($billA)->not->toBe($billB)->and(TableSession::withoutTenancy()->whereNull('closed_at')->count())->toBe(2);
    $this->withCookie(config('staff.device_cookie'), $this->token)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->has('occupied', 2)->where('occupied.0.table', 'Take Away')->where('occupied.0.bills.0.guests', ['Budi']));

    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/meja-terisi/tagihan/{$billA}/lunas")
        ->assertSessionHas('notice', 'Take Away lunas. Meja bisa dipakai tamu berikutnya.');
    expect(TableSession::withoutTenancy()->whereNull('closed_at')->count())->toBe(1);
});

it('shows the guest\'s name on the kitchen screen and bills each order apart in Odoo, without a table', function () {
    $a = takeawayOrder($this, 'Budi');
    $b = takeawayOrder($this, 'Sari');
    app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($a, $b) {
        app(DecideGuestOrder::class)->confirm($a, $this->waiter, []);
        app(DecideGuestOrder::class)->confirm($b, $this->waiter, []);
    });
    [, $kitchen] = makeDevice($this->t, 'kitchen');
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '2468']);
    $this->withCookie(config('staff.device_cookie'), $kitchen)->get('/staf/layar/dapur')
        ->assertInertia(fn ($page) => $page->where('tickets.0.table', 'Take Away · Budi')->where('tickets.1.table', 'Take Away · Sari'));

    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/layar/dapur/keluar', ['line_ids' => GuestOrderLine::withoutTenancy()->pluck('id')->all()]);
    $this->withCookie(config('staff.device_cookie'), $kitchen)->post('/staf/siap-saji/antar', ['line_ids' => GuestOrderLine::withoutTenancy()->pluck('id')->all()]);
    foreach (Submission::withoutTenancy()->where('type', 'table_bill')->get() as $bill) {
        expect($bill->payload['table'])->toStartWith('Take Away · ');
        app()->call([new PushSubmissionToOdoo($bill->id), 'handle']);
    }

    $orders = collect($this->odoo->records['pos.order'])->values();
    expect($orders)->toHaveCount(2)
        ->and($orders->every(fn ($o) => ! isset($o['table_id'])))->toBeTrue()
        ->and(Submission::withoutTenancy()->where('type', 'table_bill')->pluck('status')->map->value->unique()->all())->toBe(['sent']);
});

it('does not move a take away order or move guests onto the take away QR', function () {
    $a = takeawayOrder($this, 'Budi');
    takeawayConfirm($this, $a);
    $session = TableSession::withoutTenancy()->sole();
    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/meja-terisi/{$session->id}/pindah", ['table_id' => $this->table->id])
        ->assertSessionHasErrors('session');

    $order = makeGuestOrder($this->t, $this->table, [['item_id' => $this->fries->id, 'qty' => 1]]);
    takeawayConfirm($this, $order);
    $seated = TableSession::withoutTenancy()->where('dining_table_id', $this->table->id)->sole();
    $this->withCookie(config('staff.device_cookie'), $this->token)->post("/staf/meja-terisi/{$seated->id}/pindah", ['table_id' => $this->takeaway->id])
        ->assertSessionHasErrors('table');
});

it('keeps the take away QR out of the floor plan tools', function () {
    $this->actingAs($this->t['user'])->put("/meja/{$this->takeaway->id}", ['client_ref' => (string) Str::uuid(), 'number' => 9, 'seats' => 2])->assertNotFound();
    $this->actingAs($this->t['user'])->post("/meja/{$this->takeaway->id}/nonaktif", ['client_ref' => (string) Str::uuid()])->assertNotFound();
});
