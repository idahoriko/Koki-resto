<?php

use App\Models\ChannelPrice;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Ordering\CashierRecap;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// Ojol: one QR per platform (GrabFood, GoFood, ShopeeFood) per outlet. Staff scan it to enter the platform's order at
// the platform's prices (imported from the Odoo 12 pricelists); a dish without a platform price is not sold there.
// Each order is its own bill like take away, named by the platform's order number.

beforeEach(function () {
    Queue::fake();
    $this->app->instance(OdooGateway::class, new FakeOdooGateway);
    $this->t = makeTenant();
    $this->t['outlet']->forceFill(['qr_ordering' => true, 'latitude' => -7.56, 'longitude' => 110.81])->save();
    $cat = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $this->steak = makeMenuItem($this->t, ['menu_category_id' => $cat->id, 'odoo_product_id' => 10, 'name' => 'Sirloin Meltique',
        'price' => 91000, 'display_price' => 91000, 'options' => [[
            'name' => 'Ukuran', 'display_type' => 'radio', 'values' => [
                ['id' => 1, 'name' => 'Small', 'price_extra' => 0, 'display_extra' => 0],
                ['id' => 2, 'name' => 'Reguler', 'price_extra' => 23000, 'display_extra' => 23000],
            ]]]]);
    $this->kampul = makeMenuItem($this->t, ['menu_category_id' => $cat->id, 'odoo_product_id' => 11, 'name' => 'Teh Kampul',
        'price' => 14000, 'display_price' => 14000, 'options' => []]);

    $file = tempnam(sys_get_temp_dir(), 'ojol');
    file_put_contents($file, json_encode(['channels' => ['gofood' => ['items' => [
        'Sirloin Meltique' => ['price' => 109000, 'extras' => ['Ukuran: Small' => 0, 'Ukuran: Reguler' => 28000]],
    ]]]]));
    $this->artisan('koki:harga-ojol', ['outlet' => $this->t['outlet']->name, 'file' => $file])->assertSuccessful();

    $this->actingAs($this->t['user'])->post("/meja/{$this->t['outlet']->id}/take-away", ['channel' => 'gofood'])->assertSessionHasNoErrors();
    $this->gofood = DiningTable::withoutTenancy()->where('channel', 'gofood')->sole();
    auth()->logout();
});

function ojolOrder($test, array $lines, string $name = 'F-123')
{
    return $test->post("/m/{$test->gofood->qr_code}/pesan", ['client_ref' => (string) Str::uuid(), 'guest' => ['name' => $name], 'lines' => $lines]);
}

it('shows only the platform\'s dishes at the platform\'s prices', function () {
    expect($this->gofood->label())->toBe('GoFood');
    $this->get("/m/{$this->gofood->qr_code}")->assertInertia(fn ($page) => $page->where('channel', 'GoFood')
        ->has('categories.0.items', 1)->where('categories.0.items.0.price', 109000)
        ->where('categories.0.items.0.options.0.values.1.extra', 28000));
});

it('takes the platform\'s order without phone or location, priced on the server', function () {
    ojolOrder($this, [['item_id' => $this->steak->id, 'qty' => 2, 'option_ids' => [2]]])->assertSessionHasNoErrors();

    $order = GuestOrder::withoutTenancy()->sole();
    expect($order)->channel->toBe('gofood')->customer_id->toBeNull()->customer_name->toBe('F-123')
        ->and((float) $order->total)->toBe(274000.0)
        ->and(Customer::withoutTenancy()->count())->toBe(0);
    $order->load('table');
    expect($order->place())->toBe('GoFood · F-123');
});

it('refuses a dish the platform does not sell', function () {
    ojolOrder($this, [['item_id' => $this->kampul->id, 'qty' => 1, 'option_ids' => []]])->assertSessionHasErrors('lines.0');
});

it('keeps guests at tables on the outlet\'s own prices', function () {
    $table = makeDiningTable($this->t, ['number' => 5, 'odoo_table_id' => 6]);
    $this->get("/m/{$table->qr_code}")->assertInertia(fn ($page) => $page->where('channel', null)->has('categories.0.items', 2));
});

it('updates the prices on a second import and drops dishes no longer listed', function () {
    $file = tempnam(sys_get_temp_dir(), 'ojol');
    file_put_contents($file, json_encode(['channels' => ['gofood' => ['items' => ['Teh Kampul' => ['price' => 17000]]]]]));
    $this->artisan('koki:harga-ojol', ['outlet' => $this->t['outlet']->name, 'file' => $file])->assertSuccessful();

    expect(ChannelPrice::withoutTenancy()->pluck('menu_item_id')->all())->toBe([$this->kampul->id]);
});

it('marks the platform on the cashier recap for orders billed by hand', function () {
    ojolOrder($this, [['item_id' => $this->steak->id, 'qty' => 1, 'option_ids' => [1]]]);
    $order = GuestOrder::withoutTenancy()->sole();
    $staff = makeStaff($this->t, '2468', ['name' => 'Rina']);
    app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($order, $staff) {
        app(DecideGuestOrder::class)->confirm($order, $staff, []);
        // On the cashier's recap once out of the kitchen and served.
        $order->lines()->update(['prepared_at' => now(), 'served_at' => now()]);
        $recap = app(CashierRecap::class);
        expect($recap->tables($this->t['outlet']))->sequence(fn ($t) => $t->channel->toBe('GoFood')->table->toBe('GoFood'));
        $line = $order->lines()->first();
        $recap->record($this->t['outlet'], $staff, [['id' => $line->id, 'qty' => 1]]);
        $entered = collect($recap->entered($this->t['outlet']))->flatMap(fn ($c) => $c['orders'])->first();
        expect($entered['channel'])->toBe('GoFood')->and($entered['guest'])->toBeNull()
            ->and($entered['table'])->toContain('F-');
    });
});
