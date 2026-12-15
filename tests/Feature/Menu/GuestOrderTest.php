<?php

use App\Models\GuestOrder;
use App\Models\Outlet;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

// POS phase P2: a guest orders from the QR on their table. Only dishes, quantities, chosen options and notes come
// from the phone; names and prices come from the outlet's menu. The order waits for the service station.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true])->save();
    $steak = makeMenuCategory($this->t, ['name' => 'Steak']);
    // Sirloin Wagyu: Rp179.000 before tax, Rp196.900 shown; Kematangan 16-18, Saus 19-21 (Black Pepper +5.000 / +5.500 shown).
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $steak->id]);
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => $steak->id, 'odoo_product_id' => 106, 'name' => 'Teh Manis Es',
        'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $this->order = fn (array $lines, ?string $ref = null) => $this->post("/m/{$this->table->qr_code}/pesan", [
        'guest' => ['name' => 'Tamu', 'phone' => '081200000001'],
        'client_ref' => $ref ?? (string) Str::uuid(),
        'lines' => $lines,
    ]);
});

function guestOrders(): Collection
{
    return GuestOrder::withoutTenancy()->with(['lines' => fn ($q) => $q->withoutGlobalScopes()])->get();
}

it('keeps the order with the menu\'s names and prices and waits for the service station', function () {
    $ref = (string) Str::uuid();

    ($this->order)([
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 21], 'note' => '  tanpa jagung  ', 'price' => 1],
        ['item_id' => $this->tea->id, 'qty' => 3, 'option_ids' => []],
    ], $ref)->assertRedirect("/m/{$this->table->qr_code}/pesanan/{$ref}");

    $order = guestOrders()->sole();
    expect($order->status)->toBe(GuestOrder::WAITING)
        ->and($order->tenant_id)->toBe($this->t['tenant']->id)
        ->and($order->outlet_id)->toBe($this->t['outlet']->id)
        ->and($order->dining_table_id)->toBe($this->table->id)
        ->and($order->item_count)->toBe(5)
        // 2 x (196.900 + 5.500) + 3 x 11.000
        ->and((float) $order->total)->toBe(437800.0);

    [$steak, $tea] = $order->lines->all();
    expect($steak->name)->toBe('Sirloin Wagyu')
        ->and($steak->odoo_product_id)->toBe($this->sirloin->odoo_product_id)
        ->and($steak->qty)->toBe(2)
        ->and((float) $steak->price)->toBe(184000.0)
        ->and((float) $steak->display_price)->toBe(202400.0)
        ->and($steak->note)->toBe('tanpa jagung')
        ->and(Str::isUuid($steak->uuid))->toBeTrue()
        ->and($steak->options)->toBe([
            ['name' => 'Kematangan', 'value_id' => 17, 'value' => 'Medium', 'price_extra' => 0, 'display_extra' => 0],
            ['name' => 'Saus', 'value_id' => 21, 'value' => 'Black Pepper', 'price_extra' => 5000, 'display_extra' => 5500],
        ])
        ->and($tea->note)->toBeNull()
        ->and($tea->options)->toBe([]);
});

it('keeps one order when the phone sends it twice', function () {
    $ref = (string) Str::uuid();
    $lines = [['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]];

    ($this->order)($lines, $ref)->assertRedirect();
    ($this->order)($lines, strtoupper($ref))->assertRedirect("/m/{$this->table->qr_code}/pesanan/{$ref}");

    expect(guestOrders())->toHaveCount(1);
});

it('refuses an order ref already sent from another table', function () {
    $ref = (string) Str::uuid();
    ($this->order)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]], $ref);
    $other = makeDiningTable($this->t, ['number' => 6]);

    $this->post("/m/{$other->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'client_ref' => $ref, 'lines' => [['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertSessionHasErrors('order');

    expect(guestOrders()->sole()->dining_table_id)->toBe($this->table->id);
});

it('refuses dishes that are not on this outlet\'s menu', function (string $case) {
    $item = match ($case) {
        'inactive' => makeMenuItem($this->t, ['odoo_product_id' => 120, 'active' => false, 'options' => []]),
        'other outlet' => makeMenuItem(['tenant' => $this->t['tenant'], 'outlet' => app(CurrentTenant::class)->run($this->t['tenant']->id,
            fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id]))], ['options' => []]),
        'other tenant' => makeMenuItem(makeTenant('Lain'), ['options' => []]),
    };

    ($this->order)([['item_id' => $item->id, 'qty' => 1, 'option_ids' => []]])->assertSessionHasErrors('lines.0');

    expect(guestOrders())->toBeEmpty();
})->with(['inactive', 'other outlet', 'other tenant']);

it('asks for exactly one value of each single-choice option', function (array $optionIds) {
    ($this->order)([['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => $optionIds]])->assertSessionHasErrors('lines.0');

    expect(guestOrders())->toBeEmpty();
})->with([
    'no sauce' => [[17]],
    'two sauces' => [[17, 19, 20]],
    'a value the dish does not have' => [[17, 19, 99]],
    'another dish\'s value' => [[17, 19, 4]],
]);

it('lets a guest pick any number of values of a multi-choice option', function () {
    $this->tea->update(['options' => [['attribute_id' => 9, 'name' => 'Tambahan', 'display_type' => 'multi', 'values' => [
        ['id' => 31, 'name' => 'Es batu dipisah', 'price_extra' => 0, 'display_extra' => 0],
        ['id' => 32, 'name' => 'Lemon', 'price_extra' => 3000, 'display_extra' => 3300],
    ]]]]);

    ($this->order)([
        ['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []],
        ['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => [31, 32]],
    ])->assertRedirect();

    expect((float) guestOrders()->sole()->total)->toBe(11000.0 + 14300.0);
});

it('limits portions, lines and notes', function (array $line) {
    ($this->order)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => [], ...$line]])->assertSessionHasErrors();

    expect(guestOrders())->toBeEmpty();
})->with([
    'no portion' => [['qty' => 0]],
    'too many portions' => [['qty' => 21]],
    'long note' => [['note' => str_repeat('a', 201)]],
]);

it('refuses an empty order or a missing ref', function () {
    $this->post("/m/{$this->table->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'client_ref' => (string) Str::uuid(), 'lines' => []])->assertSessionHasErrors('lines');
    $this->post("/m/{$this->table->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'lines' => [['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]]])
        ->assertSessionHasErrors('client_ref');

    expect(guestOrders())->toBeEmpty();
});

it('only shows the menu while the outlet does not take orders from the table', function () {
    $this->t['outlet']->forceFill(['qr_ordering' => false])->save();

    $this->get("/m/{$this->table->qr_code}")->assertInertia(fn ($page) => $page->where('ordering', false));
    ($this->order)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]])->assertSessionHasErrors('order');

    expect(guestOrders())->toBeEmpty();
});

it('does not take orders for an unknown code or a table no longer in use', function () {
    $this->post('/m/abcdefghjkmn/pesan', ['client_ref' => (string) Str::uuid(), 'lines' => []])->assertNotFound();
    $this->table->forceFill(['active' => false])->save();
    ($this->order)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]])->assertNotFound();

    expect(guestOrders())->toBeEmpty();
});

it('shows the guest their order while it waits', function () {
    $ref = (string) Str::uuid();
    ($this->order)([['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [16, 20], 'note' => 'saus dipisah']], $ref);

    $this->get("/m/{$this->table->qr_code}/pesanan/{$ref}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('pesan/Pesanan')
            ->where('table', 'Meja 5')
            ->where('outlet.theme', 'obonk')
            ->where('order.client_ref', $ref)
            ->where('order.status', 'waiting')
            ->where('order.total', 393800)
            ->where('order.lines.0', ['item_id' => $this->sirloin->id, 'option_ids' => [16, 20], 'name' => 'Sirloin Wagyu', 'qty' => 2, 'ordered_qty' => 2, 'options' => ['Medium Rare', 'Mushroom'], 'note' => 'saus dipisah', 'subtotal' => 393800, 'ready' => false, 'served' => false, 'cancelled' => []])
            ->missing('order.lines.0.odoo_product_id'));
});

it('shows an order only through the QR of its own table', function () {
    $ref = (string) Str::uuid();
    ($this->order)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]], $ref);
    $other = makeDiningTable($this->t, ['number' => 6]);

    $this->get("/m/{$other->qr_code}/pesanan/{$ref}")->assertNotFound()
        ->assertInertia(fn ($page) => $page->component('pesan/TidakDitemukan')->missing('order'));
    $this->get("/m/{$this->table->qr_code}/pesanan/".Str::uuid())->assertNotFound();
});

it('slows down a phone flooding the service station', function () {
    foreach (range(1, 10) as $i) {
        ($this->order)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]]);
    }

    ($this->order)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]])->assertStatus(429);
    expect(guestOrders())->toHaveCount(10);
});

// Ordering from anywhere with internet (mobile data, no outlet Wi-Fi), but only near the outlet: when back office set
// the outlet's location, the phone sends its own and the server checks the distance. Only the distance is kept.
describe('near the outlet', function () {
    beforeEach(function () {
        $this->t['outlet']->forceFill(['latitude' => -7.5677, 'longitude' => 110.8115, 'order_radius_m' => 150])->save();
        $this->near = fn (?array $location, ?string $ref = null) => $this->post("/m/{$this->table->qr_code}/pesan", array_filter([
            'guest' => ['name' => 'Tamu', 'phone' => '081200000001'],
            'client_ref' => $ref ?? (string) Str::uuid(),
            'lines' => [['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]],
            'location' => $location,
        ]));
    });

    it('takes an order from a phone at the outlet and keeps only the distance', function () {
        // 0.0005 degrees of latitude is about 56 m.
        ($this->near)(['lat' => -7.5682, 'lng' => 110.8115, 'accuracy' => 20])->assertRedirect();

        $order = guestOrders()->sole();
        expect($order->distance_m)->toBe(56)
            ->and($order->location_accuracy_m)->toBe(20)
            ->and(array_keys($order->getAttributes()))->not->toContain('latitude', 'longitude', 'lat', 'lng');
    });

    it('refuses an order sent from far away', function () {
        ($this->near)(['lat' => -7.5777, 'lng' => 110.8115, 'accuracy' => 15])
            ->assertSessionHasErrors(['location' => 'Pesanan dari meja hanya bisa dikirim di Obonk Solo. Lokasi HP Anda sekitar 1,1 km dari outlet.']);

        expect(guestOrders())->toBeEmpty();
    });

    it('asks for the location when the phone did not send it', function () {
        ($this->near)(null)->assertSessionHasErrors('location');

        expect(guestOrders())->toBeEmpty();
    });

    it('gives an imprecise reading the benefit of the doubt up to a limit', function () {
        // About 200 m away, reading accurate to 80 m: it may well be inside the 150 m circle.
        ($this->near)(['lat' => -7.5695, 'lng' => 110.8115, 'accuracy' => 80])->assertRedirect();
        // About 300 m away: an uncertain reading only earns 100 m.
        ($this->near)(['lat' => -7.5704, 'lng' => 110.8115, 'accuracy' => 500])->assertSessionHasErrors('location');
        // A reading that could be anywhere in town.
        ($this->near)(['lat' => -7.5677, 'lng' => 110.8115, 'accuracy' => 1500])->assertSessionHasErrors('location');

        expect(guestOrders())->toHaveCount(1);
    });

    it('uses the default radius when back office did not choose one', function () {
        config(['ordering.radius_m' => 400]);
        $this->t['outlet']->forceFill(['order_radius_m' => null])->save();

        ($this->near)(['lat' => -7.5704, 'lng' => 110.8115, 'accuracy' => 10])->assertRedirect();
    });

    it('refuses coordinates that are not on earth', function () {
        ($this->near)(['lat' => -97, 'lng' => 110.8115, 'accuracy' => 10])->assertSessionHasErrors('location.lat');
    });

    it('returns the order already sent on a retry', function () {
        $ref = (string) Str::uuid();
        ($this->near)(['lat' => -7.5677, 'lng' => 110.8115, 'accuracy' => 10], $ref)->assertRedirect();
        ($this->near)(null, $ref)->assertRedirect("/m/{$this->table->qr_code}/pesanan/{$ref}");

        expect(guestOrders())->toHaveCount(1);
    });
});

it('takes orders without a location while the outlet has none', function () {
    ($this->order)([['item_id' => $this->tea->id, 'qty' => 1, 'option_ids' => []]])->assertRedirect();

    expect(guestOrders()->sole()->distance_m)->toBeNull();
    $this->get("/m/{$this->table->qr_code}")->assertInertia(fn ($page) => $page->where('nearby', false));
});

it('tells the menu page when the order needs the phone\'s location', function () {
    $this->t['outlet']->forceFill(['latitude' => -7.5677, 'longitude' => 110.8115])->save();

    $this->get("/m/{$this->table->qr_code}")->assertInertia(fn ($page) => $page->where('nearby', true)->missing('outlet.latitude'));
});
