<?php

use App\Models\ChannelPrice;
use App\Models\DiningTable;
use App\Models\TableBill;
use App\Models\TableSession;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;

// Staff of one tenant never see, pay, move, or unlock another tenant's tables in use, nor move guests to its tables.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $teaB = makeMenuItem($this->b, ['name' => 'Teh B', 'options' => []]);
    $tableB = makeDiningTable($this->b, ['number' => 9]);
    $this->tableB2 = makeDiningTable($this->b, ['number' => 10]);
    $order = makeGuestOrder($this->b, $tableB, [['item_id' => $teaB->id, 'qty' => 1]]);
    $staffB = makeStaff($this->b, '1357', ['name' => 'Sari']);
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($order, $staffB, []));
    $this->sessionB = TableSession::withoutTenancy()->sole();
    $this->billB = TableBill::withoutTenancy()->sole();

    $this->staffA = makeStaff($this->a, '2468', ['name' => 'Rina']);
    $this->leadA = makeStaff($this->a, '9753', ['name' => 'Bayu', 'role' => 'lead']);
    $this->tableA = makeDiningTable($this->a, ['number' => 1]);
    [, $this->tokenA] = makeDevice($this->a, 'station');
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->post('/staf/masuk', ['staff_member_id' => $this->staffA->id, 'pin' => '2468']);
});

it('does not list another tenant\'s tables in use or free tables', function () {
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->has('occupied', 0)->where('freeTables', [['id' => $this->tableA->id, 'label' => 'Meja 1']]));
});

it('cannot pay, move, or unlock another tenant\'s table', function () {
    $as = fn () => $this->withCookie(config('staff.device_cookie'), $this->tokenA);

    $as()->post("/staf/meja-terisi/tagihan/{$this->billB->id}/lunas")->assertNotFound();
    $as()->post("/staf/meja-terisi/{$this->sessionB->id}/pindah", ['table_id' => $this->tableA->id])->assertNotFound();
    $as()->post("/staf/meja-terisi/{$this->sessionB->id}/buka", ['manager_id' => $this->leadA->id, 'pin' => '9753', 'reason' => 'x'])->assertNotFound();

    expect($this->billB->fresh()->paid_at)->toBeNull()
        ->and($this->sessionB->fresh())->closed_at->toBeNull()->dining_table_id->not->toBe($this->tableA->id);
});

it('cannot move its own guests to another tenant\'s table', function () {
    $teaA = makeMenuItem($this->a, ['name' => 'Teh A', 'options' => []]);
    $order = makeGuestOrder($this->a, $this->tableA, [['item_id' => $teaA->id, 'qty' => 1]]);
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->post("/staf/pesanan/{$order->id}/konfirmasi", []);
    $session = TableSession::withoutTenancy()->where('dining_table_id', $this->tableA->id)->sole();

    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->post("/staf/meja-terisi/{$session->id}/pindah", ['table_id' => $this->tableB2->id])
        ->assertSessionHasErrors('table_id');
    expect($session->fresh()->closed_at)->toBeNull();
});

it('cannot make a take away QR for another tenant\'s outlet', function () {
    $this->actingAs($this->a['user'])->post("/meja/{$this->b['outlet']->id}/take-away")->assertNotFound();

    expect(DiningTable::withoutTenancy()->where('takeaway', true)->count())->toBe(0);
});

it('keeps ojol prices to their own tenant', function () {
    $item = makeMenuItem($this->b, ['name' => 'Sirloin', 'price' => 100, 'display_price' => 100, 'options' => []]);
    app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => ChannelPrice::create(['outlet_id' => $this->b['outlet']->id, 'menu_item_id' => $item->id, 'channel' => 'gofood', 'price' => 120]));

    app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => expect(ChannelPrice::count())->toBe(0));
});
