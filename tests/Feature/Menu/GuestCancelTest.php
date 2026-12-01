<?php

use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Ordering\DecideGuestOrder;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

// A guest may cancel their own order only while it waits for the service station: it has not reached the kitchen.
// Afterwards the waiter is needed. Every cancellation, and every refusal by the service station, is kept for the
// cancellations report.

beforeEach(function () {
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    $this->sirloin = makeMenuItem($this->t);
    $this->tea = makeMenuItem($this->t, ['odoo_product_id' => 106, 'name' => 'Teh Manis Es', 'price' => 10000, 'display_price' => 11000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);
    $this->order = makeGuestOrder($this->t, $this->table, [
        ['item_id' => $this->sirloin->id, 'qty' => 2, 'option_ids' => [17, 20]],
        ['item_id' => $this->tea->id, 'qty' => 1],
    ]);
    $this->cancelUrl = "/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}/batal";
});

function cancellations(): Collection
{
    return GuestOrderCancellation::withoutTenancy()->orderBy('id')->get();
}

it('lets the guest cancel an order that has not reached the kitchen', function () {
    $this->get("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}")->assertInertia(fn ($page) => $page->where('order.can_cancel', true));

    $this->post($this->cancelUrl)->assertRedirect("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}")->assertSessionHasNoErrors();

    expect(GuestOrder::withoutTenancy()->find($this->order->id))->status->toBe(GuestOrder::CANCELLED)
        ->and(cancellations()->map->only('stage', 'name', 'qty', 'cancelled_by')->all())->toBe([
            ['stage' => 'tamu', 'name' => 'Sirloin Wagyu', 'qty' => 2, 'cancelled_by' => null],
            ['stage' => 'tamu', 'name' => 'Teh Manis Es', 'qty' => 1, 'cancelled_by' => null],
        ])
        ->and((float) cancellations()->sum('value'))->toBe(2 * 196900.0 + 11000.0);
    $this->get("/m/{$this->table->qr_code}/pesanan/{$this->order->client_ref}")
        ->assertInertia(fn ($page) => $page->where('order.status', 'cancelled')->where('order.can_cancel', false));
});

it('takes the cancelled order off the service station\'s new orders', function () {
    $this->post($this->cancelUrl);
    [, $token] = makeDevice($this->t, 'station');
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $this->waiter->id, 'pin' => '1357']);

    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/pesanan')
        ->assertInertia(fn ($page) => $page->has('waiting', 0)->where('recent.0.status', 'cancelled'));
});

it('sends the guest to a waiter once the order is in the kitchen', function () {
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($this->order, $this->waiter, []));

    $this->post($this->cancelUrl)->assertSessionHasErrors(['order' => 'Pesanan sudah masuk dapur. Untuk membatalkan, panggil pelayan.']);

    expect(GuestOrder::withoutTenancy()->find($this->order->id)->status)->toBe(GuestOrder::CONFIRMED)
        ->and(cancellations())->toBeEmpty();
});

it('cancels only through the QR of the order\'s own table', function () {
    $other = makeDiningTable($this->t, ['number' => 6]);

    $this->post("/m/{$other->qr_code}/pesanan/{$this->order->client_ref}/batal")->assertNotFound();
    $this->post("/m/{$this->table->qr_code}/pesanan/".Str::uuid().'/batal')->assertNotFound();

    expect(GuestOrder::withoutTenancy()->find($this->order->id)->status)->toBe(GuestOrder::WAITING);
});

it('keeps the service station\'s refusals with the cancellations', function () {
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => app(DecideGuestOrder::class)->reject($this->order, $this->waiter, 'Salah meja'));

    expect(cancellations()->map->only('stage', 'qty', 'reason', 'cancelled_by')->all())->toBe([
        ['stage' => 'pelayan', 'qty' => 2, 'reason' => 'Salah meja', 'cancelled_by' => $this->waiter->id],
        ['stage' => 'pelayan', 'qty' => 1, 'reason' => 'Salah meja', 'cancelled_by' => $this->waiter->id],
    ]);
});
