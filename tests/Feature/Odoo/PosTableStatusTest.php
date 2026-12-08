<?php

use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use Illuminate\Support\Facades\Artisan;

// The Odoo cashier (resto_bridge) colours its floor plan from the QR orders of each table: a new order waiting for a
// waiter, confirmed with nothing out of the kitchen yet, cooking (some dishes out), and on the bill in Odoo. It reads
// them from the outlet's secret address; only table ids and statuses leave the app, no guest details.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->forceFill(['pos_screen_token' => str_repeat('a', 40)])->save();
    $this->item = makeMenuItem($this->t, ['options' => []]);
    $this->tables = collect(range(1, 5))->mapWithKeys(fn ($n) => [$n => makeDiningTable($this->t, ['number' => $n, 'odoo_table_id' => 100 + $n])]);
    $this->order = function (int $table, string $status, array $lines) {
        $order = makeGuestOrder($this->t, $this->tables[$table], array_map(fn () => ['item_id' => $this->item->id, 'qty' => 1], $lines));
        $order->forceFill(['status' => $status])->save();
        foreach (GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->orderBy('id')->get() as $i => $line) {
            $line->forceFill($lines[$i])->save();
        }

        return $order;
    };
});

function tableStatus($test, ?string $token = null)
{
    return $test->getJson('/kasir/'.($token ?? str_repeat('a', 40)).'/meja');
}

it('tells the cashier where each table is', function () {
    ($this->order)(1, GuestOrder::WAITING, [[]]);
    ($this->order)(2, GuestOrder::CONFIRMED, [[], []]);
    ($this->order)(3, GuestOrder::CONFIRMED, [['prepared_at' => now()], []]);
    ($this->order)(4, GuestOrder::CONFIRMED, [['prepared_at' => now(), 'billed_at' => now()], ['prepared_at' => now(), 'billed_at' => now()]]);
    ($this->order)(5, GuestOrder::REJECTED, [[]]);

    tableStatus($this)->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertExactJson(['tables' => [
            '101' => ['number' => 1, 'status' => 'masuk'],
            '102' => ['number' => 2, 'status' => 'konfirmasi'],
            '103' => ['number' => 3, 'status' => 'masak'],
            '104' => ['number' => 4, 'status' => 'tagihan'],
        ]]);
});

it('shows a new order before what the table already has on its bill', function () {
    ($this->order)(1, GuestOrder::CONFIRMED, [['prepared_at' => now(), 'billed_at' => now()]]);
    ($this->order)(1, GuestOrder::WAITING, [[]]);

    expect(tableStatus($this)->json('tables.101.status'))->toBe('masuk');
});

it('keeps a table cooking until every dish out is on the bill, and skips cancelled dishes', function () {
    ($this->order)(1, GuestOrder::CONFIRMED, [['prepared_at' => now(), 'billed_at' => now()], ['prepared_at' => now()]]);
    ($this->order)(2, GuestOrder::CONFIRMED, [['prepared_at' => now(), 'billed_at' => now()], ['cancelled_at' => now(), 'qty' => 0]]);

    expect(tableStatus($this)->json('tables'))->toMatchArray([
        '101' => ['number' => 1, 'status' => 'masak'],
        '102' => ['number' => 2, 'status' => 'tagihan'],
    ]);
});

it('forgets orders older than the day\'s service', function () {
    ($this->order)(1, GuestOrder::WAITING, [[]])->forceFill(['created_at' => now()->subHours(13)])->save();

    expect(tableStatus($this)->json('tables'))->toBe([]);
});

it('answers nothing to an unknown address', function () {
    tableStatus($this, str_repeat('b', 40))->assertNotFound();
});

it('gives an outlet its cashier address once, and a new one on request', function () {
    $outlet = $this->t['outlet'];
    $outlet->forceFill(['pos_screen_token' => null])->save();

    Artisan::call('koki:alamat-kasir', ['outlet' => $outlet->id]);
    $first = $outlet->fresh()->pos_screen_token;
    expect($first)->toHaveLength(40)->and(Artisan::output())->toContain("/kasir/{$first}/meja");

    Artisan::call('koki:alamat-kasir', ['outlet' => $outlet->id]);
    expect($outlet->fresh()->pos_screen_token)->toBe($first);

    Artisan::call('koki:alamat-kasir', ['outlet' => $outlet->id, '--baru' => true]);
    expect($outlet->fresh()->pos_screen_token)->not->toBe($first);
});
