<?php

use App\Models\Device;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\KitchenTicket;
use App\Models\Submission;
use App\Ordering\DecideGuestOrder;
use App\Ordering\KitchenTickets;
use App\Submissions\SubmissionType;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;

// Kitchen and bar tickets on Bluetooth receipt printers instead of the screens. A confirmed order prints one ticket
// per station on the printer device that took the station; its dishes wait on Siap saji as "Sedang dibuat" until a
// waiter serves them. Cancelled portions print a cancel ticket; the service station reprints and sees printer trouble.

beforeEach(function () {
    Queue::fake();
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['pos_tax_included' => true, 'qr_ordering' => true, 'odoo_pos_config_id' => 1, 'bills_to_odoo' => false, 'kitchen_tickets' => true])->save();
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    $this->manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    $steaks = makeMenuCategory($this->t, ['name' => 'Steak', 'station' => 'dapur']);
    $drinks = makeMenuCategory($this->t, ['name' => 'Minuman', 'station' => 'bar', 'sequence' => 3]);
    $coffee = makeMenuCategory($this->t, ['name' => 'Espresso Base', 'station' => 'barista', 'sequence' => 4]);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $steaks->id]);
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => $drinks->id, 'odoo_product_id' => 106, 'name' => 'Teh Manis Es',
        'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->latte = makeMenuItem($this->t, ['menu_category_id' => $coffee->id, 'odoo_product_id' => 107, 'name' => 'Cafe Latte',
        'price' => 25000, 'display_price' => 27500, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);

    [$this->printerA, $this->printerTokenA] = makeDevice($this->t, 'printer');
    [$this->printerB, $this->printerTokenB] = makeDevice($this->t, 'printer');
    [, $this->station] = makeDevice($this->t, 'station');
});

function ticketOrder($test, array $lines)
{
    $order = makeGuestOrder($test->t, $test->table, $lines);
    app(CurrentTenant::class)->run($test->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($order, $test->waiter, []));

    return $order->fresh();
}

/** A printer device, signed in, that prints the given stations. */
function printerFor($test, string $token, array $stations)
{
    $test->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $test->waiter->id, 'pin' => '1357'])
        ->assertRedirect('/staf/printer');
    $test->withCookie(config('staff.device_cookie'), $token)->post('/staf/printer/stasiun', ['stations' => $stations])->assertRedirect();

    // JSON requests carry cookies only with credentials, as the page's fetch does (same-origin).
    return $test->withCredentials()->withCookie(config('staff.device_cookie'), $token);
}

function atStation($test)
{
    $test->withCookie(config('staff.device_cookie'), $test->station)->post('/staf/masuk', ['staff_member_id' => $test->waiter->id, 'pin' => '1357']);

    return $test->withCookie(config('staff.device_cookie'), $test->station);
}

it('makes one ticket per station when the order is confirmed, and its dishes wait on Siap saji as being made', function () {
    $order = ticketOrder($this, [
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 20], 'note' => 'saus dipisah'],
        ['item_id' => $this->tea->id, 'qty' => 3],
        ['item_id' => $this->latte->id, 'qty' => 1],
    ]);

    expect($order->kitchen_tickets)->toBeTrue();
    $tickets = KitchenTicket::withoutTenancy()->where('guest_order_id', $order->id)->orderBy('station')->get();
    expect($tickets->pluck('station')->all())->toBe(['bar', 'barista', 'dapur'])
        ->and($tickets->pluck('kind')->unique()->all())->toBe(['order']);
    $kitchen = $tickets->firstWhere('station', 'dapur')->payload;
    expect($kitchen['place'])->toBe('Meja 5')
        ->and($kitchen['waiter'])->toBe('Rina')
        ->and($kitchen['lines'])->toHaveCount(1)
        ->and($kitchen['lines'][0])->toMatchArray(['name' => 'Sirloin Wagyu', 'qty' => 2, 'note' => 'saus dipisah']);

    atStation($this)->get('/staf/siap-saji')->assertInertia(fn ($page) => $page
        ->has('tickets', 1)
        ->where('tickets.0.table', 'Meja 5')
        ->where('tickets.0.making', true)
        ->has('tickets.0.lines', 3)
        ->where('tickets.0.lines.0.making', true));
});

it('prints nothing for an outlet on the kitchen screens', function () {
    $this->t['outlet']->forceFill(['kitchen_tickets' => false])->save();
    $order = ticketOrder($this, [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [17, 20]]]);

    expect($order->kitchen_tickets)->toBeFalse()
        ->and(KitchenTicket::withoutTenancy()->count())->toBe(0);
    atStation($this)->get('/staf/siap-saji')->assertInertia(fn ($page) => $page->has('tickets', 0));
});

it('gives each printer device the tickets of its stations with a connected printer, once', function () {
    $a = printerFor($this, $this->printerTokenA, ['dapur', 'bar']);
    $order = ticketOrder($this, [
        ['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [17, 20]],
        ['item_id' => $this->tea->id, 'qty' => 2],
        ['item_id' => $this->latte->id, 'qty' => 1],
    ]);

    // The bar printer is off: only the kitchen ticket comes.
    $first = $a->postJson('/staf/printer/antrean', ['connected' => ['dapur']])->assertOk()->json('tickets');
    expect($first)->toHaveCount(1)
        ->and($first[0])->toMatchArray(['station' => 'dapur', 'label' => 'Dapur', 'kind' => 'order', 'place' => 'Meja 5', 'number' => $order->id]);

    $both = $a->postJson('/staf/printer/antrean', ['connected' => ['dapur', 'bar', 'barista']])->json('tickets');
    expect(collect($both)->pluck('station')->all())->toBe(['dapur', 'bar']);

    $a->postJson('/staf/printer/tercetak', ['ids' => collect($both)->pluck('id')->all()])->assertOk()->assertJson(['printed' => 2]);
    expect($a->postJson('/staf/printer/antrean', ['connected' => ['dapur', 'bar']])->json('tickets'))->toBe([]);

    // The second tablet takes barista (Senyawa) and prints its ticket.
    $b = printerFor($this, $this->printerTokenB, ['barista']);
    $barista = $b->postJson('/staf/printer/antrean', ['connected' => ['barista']])->json('tickets');
    expect($barista)->toHaveCount(1)->and($barista[0]['lines'][0]['name'])->toBe('Cafe Latte');
    // A device cannot mark another device's station printed (signed in again: tests share one session).
    $a = printerFor($this, $this->printerTokenA, ['dapur', 'bar']);
    $a->postJson('/staf/printer/tercetak', ['ids' => [$barista[0]['id']]])->assertJson(['printed' => 0]);
});

it('tells the printer page which tickets wait for a printer that is not connected, so the tablet sounds for them', function () {
    $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(19, 30, 0));
    $a = printerFor($this, $this->printerTokenA, ['dapur', 'bar']);
    ticketOrder($this, [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [17, 20]], ['item_id' => $this->tea->id, 'qty' => 1]]);
    $bar = KitchenTicket::withoutTenancy()->where('station', 'bar')->sole();

    // The kitchen printer is connected: its ticket prints; the bar ticket waits, and so does nothing of another device.
    $this->travel(25)->seconds();
    $answer = $a->postJson('/staf/printer/antrean', ['connected' => ['dapur']])->assertOk()->json();
    expect(collect($answer['tickets'])->pluck('station')->all())->toBe(['dapur'])
        ->and($answer['waiting'])->toBe([['station' => 'bar', 'label' => 'Bar', 'ids' => [$bar->id], 'seconds' => 25]]);

    // Both connected: nothing waits.
    expect($a->postJson('/staf/printer/antrean', ['connected' => ['dapur', 'bar']])->json('waiting'))->toBe([]);

    // Printed tickets, and tickets older than KEEP_HOURS, do not wait.
    $bar->forceFill(['printed_at' => now()])->save();
    expect($a->postJson('/staf/printer/antrean', ['connected' => []])->json('waiting'))->toHaveCount(1)
        ->and($a->postJson('/staf/printer/antrean', ['connected' => []])->json('waiting.0.station'))->toBe('dapur');
    $this->travel(KitchenTickets::KEEP_HOURS + 1)->hours();
    expect($a->postJson('/staf/printer/antrean', ['connected' => []])->json('waiting'))->toBe([]);
});

it('tells every staff page which stations the device prints, so printing resumes after a page reload', function () {
    printerFor($this, $this->printerTokenA, ['dapur', 'bar']);

    $this->withCookie(config('staff.device_cookie'), $this->printerTokenA)->get('/staf/siap-saji')
        ->assertInertia(fn ($page) => $page->component('staf/SiapSaji')
            ->where('printing', [['key' => 'dapur', 'label' => 'Dapur'], ['key' => 'bar', 'label' => 'Bar']]));
    atStation($this)->get('/staf/pesanan')->assertInertia(fn ($page) => $page->where('printing', []));
});

it('moves a station to the device that takes it', function () {
    printerFor($this, $this->printerTokenA, ['dapur', 'bar']);
    printerFor($this, $this->printerTokenB, ['bar', 'pastry']);

    expect(Device::withoutTenancy()->find($this->printerA->id)->print_stations)->toBe(['dapur'])
        ->and(Device::withoutTenancy()->find($this->printerB->id)->print_stations)->toBe(['bar', 'pastry']);
});

it('counts a dish of a ticket out when the waiter serves it, and sends it to the cashier', function () {
    $order = ticketOrder($this, [['item_id' => $this->tea->id, 'qty' => 2]]);
    $line = GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->sole();

    atStation($this)->post('/staf/siap-saji/antar', ['line_ids' => [$line->id]])->assertRedirect();

    $line->refresh();
    expect($line->served_at)->not->toBeNull()->and($line->prepared_at)->not->toBeNull();
    atStation($this)->get('/staf/kasir')->assertInertia(fn ($page) => $page->has('tables', 1));
});

it('cancels a dish being made with the manager\'s PIN and prints a cancel ticket', function () {
    $order = ticketOrder($this, [['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 20]]]);
    $line = GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->sole();

    atStation($this)->get('/staf/pesanan')->assertInertia(fn ($page) => $page
        ->where('recent.0.billed.0.kitchen', true)
        ->where('recent.0.tickets', false));

    atStation($this)->post("/staf/pesanan/baris/{$line->id}/batal-kasir", ['qty' => 1, 'reason' => 'Bahan habis', 'manager_id' => $this->manager->id, 'pin' => '0000'])
        ->assertSessionHasErrors('pin');
    expect($line->fresh()->qty)->toBe(2);

    atStation($this)->post("/staf/pesanan/baris/{$line->id}/batal-kasir", ['qty' => 1, 'reason' => 'Bahan habis', 'manager_id' => $this->manager->id, 'pin' => '9090'])
        ->assertSessionHas('notice', fn ($n) => str_contains($n, 'Tiket BATAL dicetak ke Dapur'));

    expect($line->fresh()->qty)->toBe(1);
    $cancel = GuestOrderCancellation::withoutTenancy()->sole();
    expect($cancel->stage)->toBe('dapur')->and($cancel->approved_by)->toBe($this->manager->id);
    $ticket = KitchenTicket::withoutTenancy()->where('kind', 'cancel')->sole();
    expect($ticket->station)->toBe('dapur')
        ->and($ticket->payload['reason'])->toBe('Bahan habis')
        ->and($ticket->payload['lines'][0])->toMatchArray(['name' => 'Sirloin Wagyu', 'qty' => 1]);
});

it('reprints the dishes not served yet with the manager\'s PIN, naming the manager on the ticket', function () {
    $order = ticketOrder($this, [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [17, 20]], ['item_id' => $this->tea->id, 'qty' => 1]]);
    $tea = GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->where('station', 'bar')->sole();
    atStation($this)->post('/staf/siap-saji/antar', ['line_ids' => [$tea->id]]);

    atStation($this)->post("/staf/pesanan/{$order->id}/cetak-ulang")->assertSessionHasErrors(['manager_id', 'pin']);
    atStation($this)->post("/staf/pesanan/{$order->id}/cetak-ulang", ['manager_id' => $this->waiter->id, 'pin' => '1357'])
        ->assertSessionHasErrors('manager_id');
    atStation($this)->post("/staf/pesanan/{$order->id}/cetak-ulang", ['manager_id' => $this->manager->id, 'pin' => '0000'])
        ->assertSessionHasErrors('pin');
    expect(KitchenTicket::withoutTenancy()->where('kind', 'reprint')->count())->toBe(0);

    atStation($this)->post("/staf/pesanan/{$order->id}/cetak-ulang", ['manager_id' => $this->manager->id, 'pin' => '9090'])
        ->assertSessionHas('notice', fn ($n) => str_contains($n, 'dicetak ulang') && str_contains($n, 'disetujui Budi'));

    $reprint = KitchenTicket::withoutTenancy()->where('kind', 'reprint')->get();
    expect($reprint)->toHaveCount(1)
        ->and($reprint[0]->station)->toBe('dapur')
        ->and($reprint[0]->payload['approved'])->toBe('Budi');
});

it('reprints one station\'s ticket from the printer device with the manager\'s PIN', function () {
    $a = printerFor($this, $this->printerTokenA, ['dapur', 'bar']);
    $order = ticketOrder($this, [['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 20]], ['item_id' => $this->tea->id, 'qty' => 1]]);
    $latte = ticketOrder($this, [['item_id' => $this->latte->id, 'qty' => 1]]);

    $a->get('/staf/printer')->assertInertia(fn ($page) => $page->missing('recent')
        ->where('managers', [['id' => $this->manager->id, 'name' => 'Budi']]));
    // The list the page loads on "Cetak ulang": this device's stations only (not barista).
    $recent = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => app(KitchenTickets::class)->recent(Device::find($this->printerA->id)));
    expect($recent->pluck('station')->all())->toBe(['bar', 'dapur'])
        ->and($recent->firstWhere('station', 'dapur'))->toMatchArray(['place' => 'Meja 5', 'dishes' => '2x Sirloin Wagyu', 'waiting' => 1]);

    $a->post('/staf/printer/cetak-ulang', ['order_id' => $order->id, 'station' => 'dapur', 'manager_id' => $this->manager->id, 'pin' => '0000'])
        ->assertSessionHasErrors('pin');
    // Another device's station is not reprinted from here.
    $a->post('/staf/printer/cetak-ulang', ['order_id' => $latte->id, 'station' => 'barista', 'manager_id' => $this->manager->id, 'pin' => '9090'])
        ->assertSessionHasErrors('station');
    $a->post('/staf/printer/cetak-ulang', ['order_id' => $order->id, 'station' => 'dapur', 'manager_id' => $this->manager->id, 'pin' => '9090'])
        ->assertSessionHas('notice', 'Tiket Dapur Meja 5 dicetak ulang, disetujui Budi.');

    $reprint = KitchenTicket::withoutTenancy()->where('kind', 'reprint')->sole();
    expect($reprint->station)->toBe('dapur')
        ->and($reprint->payload['lines'])->toHaveCount(1)
        ->and($reprint->payload['lines'][0])->toMatchArray(['name' => 'Sirloin Wagyu', 'qty' => 2]);
});

it('prints a ticket once more, without a PIN, when the printer dropped right after printing it', function () {
    printerFor($this, $this->printerTokenB, ['barista']);
    $a = printerFor($this, $this->printerTokenA, ['dapur', 'bar']);
    ticketOrder($this, [['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 20]], ['item_id' => $this->tea->id, 'qty' => 1]]);
    ticketOrder($this, [['item_id' => $this->latte->id, 'qty' => 1]]);
    $kitchen = KitchenTicket::withoutTenancy()->where('station', 'dapur')->sole();
    $bar = KitchenTicket::withoutTenancy()->where('station', 'bar')->sole();
    $coffee = KitchenTicket::withoutTenancy()->where('station', 'barista')->sole();

    // Not printed yet: nothing to print again (it simply waits for the printer).
    $a->postJson('/staf/printer/cetak-lagi', ['ids' => [$kitchen->id]])->assertJson(['made' => 0]);
    $a->postJson('/staf/printer/tercetak', ['ids' => [$kitchen->id, $bar->id]])->assertJson(['printed' => 2]);
    KitchenTicket::withoutTenancy()->whereKey($coffee->id)->update(['printed_at' => now(), 'printed_by' => $this->printerB->id]);

    // Only this device's own tickets: another device's station is left alone.
    $a->postJson('/staf/printer/cetak-lagi', ['ids' => [$kitchen->id, $coffee->id]])->assertJson(['made' => 1]);
    $again = KitchenTicket::withoutTenancy()->where('payload->again_of', $kitchen->id)->sole();
    expect($again->station)->toBe('dapur')
        ->and($again->kind)->toBe('order')
        ->and($again->printed_at)->toBeNull()
        ->and($again->payload['lines'])->toBe($kitchen->payload['lines']);
    $queued = $a->postJson('/staf/printer/antrean', ['connected' => ['dapur']])->json('tickets');
    expect($queued)->toHaveCount(1)
        ->and($queued[0])->toMatchArray(['id' => $again->id, 'again_of' => $kitchen->id, 'place' => 'Meja 5']);

    // Once per ticket, and not a copy of a copy.
    $a->postJson('/staf/printer/cetak-lagi', ['ids' => [$kitchen->id]])->assertJson(['made' => 0]);
    $a->postJson('/staf/printer/tercetak', ['ids' => [$again->id]]);
    $a->postJson('/staf/printer/cetak-lagi', ['ids' => [$again->id]])->assertJson(['made' => 0]);

    // Later than AGAIN_MINUTES it takes the manager's PIN (Cetak ulang tiket).
    $this->travel(KitchenTickets::AGAIN_MINUTES + 1)->minutes();
    $a->postJson('/staf/printer/cetak-lagi', ['ids' => [$bar->id]])->assertJson(['made' => 0]);
    expect(KitchenTicket::withoutTenancy()->count())->toBe(4);
});

it('tells the service station when tickets do not print', function () {
    $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(19, 30, 0));
    ticketOrder($this, [['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [17, 20]], ['item_id' => $this->tea->id, 'qty' => 1]]);
    $problems = fn () => app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => app(KitchenTickets::class)->problems($this->t['outlet']->fresh()));

    expect($problems())->toContain('Belum ada perangkat yang mencetak tiket Dapur. Buka halaman Printer dapur/bar dan pilih printernya.');

    $a = printerFor($this, $this->printerTokenA, ['dapur', 'bar', 'barista']);
    $a->postJson('/staf/printer/antrean', ['connected' => ['dapur', 'barista']]);
    $p = $problems();
    expect($p)->toContain('Printer Bar belum tersambung di HP gudang. Pilih printernya di halaman Printer dapur/bar.')
        ->and(collect($p)->filter(fn ($x) => str_contains($x, 'Dapur') || str_contains($x, 'Barista')))->toBeEmpty();

    // The kitchen printer drops: a few seconds while the page connects it again are not reported; longer is.
    $a->postJson('/staf/printer/antrean', ['connected' => ['dapur', 'barista']]);
    $this->travel(10)->seconds();
    $a->postJson('/staf/printer/antrean', ['connected' => ['barista']]);
    expect(collect($problems())->filter(fn ($x) => str_contains($x, 'Dapur')))->toBeEmpty();
    $this->travel(15)->seconds();
    $a->postJson('/staf/printer/antrean', ['connected' => ['barista']]);
    expect($problems())->toContain('Printer Dapur terputus dari HP gudang sejak 19.30. Nyalakan atau dekatkan printer; bila tetap putus, tekan Sambung lagi.');
    $a->postJson('/staf/printer/antrean', ['connected' => ['dapur', 'barista']]);
    expect(collect($problems())->filter(fn ($x) => str_contains($x, 'Printer Dapur')))->toBeEmpty();

    $this->travel(2)->minutes();
    expect($problems())->toContain('Halaman printer di HP gudang tidak terbuka atau tanpa sinyal, jadi tiket Dapur tidak tercetak.')
        ->toContain('1 tiket Bar belum tercetak.');

    atStation($this)->get('/staf/pesanan')->assertInertia(fn ($page) => $page->has('printerProblems'));
});

it('lets the back office switch an outlet to printed tickets', function () {
    $this->actingAs($this->t['user'])->patch("/meja/tiket/{$this->t['outlet']->id}", ['on' => false])->assertRedirect();
    expect($this->t['outlet']->fresh()->kitchen_tickets)->toBeFalse();
});

it('keeps the printer endpoints for signed-in staff on a paired device', function () {
    // The page reads 401 as "signed out": sign in again, then connect the printers.
    $this->postJson('/staf/printer/antrean', ['connected' => []])->assertUnauthorized();
    $this->withCredentials()->withCookie(config('staff.device_cookie'), $this->printerTokenA)
        ->postJson('/staf/printer/antrean', ['connected' => []])->assertUnauthorized()->assertJson(['message' => 'Sesi staf habis. Masuk lagi dengan PIN.']);
    expect(Submission::withoutTenancy()->where('type', SubmissionType::TableBill)->count())->toBe(0);
});
