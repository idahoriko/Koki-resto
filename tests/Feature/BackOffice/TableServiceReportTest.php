<?php

use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\Outlet;
use App\Models\Submission;
use App\Models\User;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;
use Illuminate\Support\Str;

// How fast table orders were served on a day, per outlet (local time): orders from the QR, minutes until the
// service station decided, minutes in the kitchen and at the bar, bills sent to the cashier, cancellations, orders
// per hour, and the day's orders. For the pilot at Obonk Solo and the go/no-go after it.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-06 21:00', 'Asia/Jakarta'));
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => makeMenuCategory($this->t, ['station' => 'dapur'])->id]);
    $this->tea = makeMenuItem($this->t, ['menu_category_id' => makeMenuCategory($this->t, ['station' => 'bar'])->id, 'name' => 'Teh',
        'price' => 5455, 'display_price' => 6000, 'options' => []]);
    $this->table = makeDiningTable($this->t, ['number' => 5]);

    // Local times, kept in UTC like the app does (Eloquent writes a date in its own time zone).
    $at = fn (string $time) => Carbon::parse(str_contains($time, '-') ? $time : "2026-12-06 {$time}", 'Asia/Jakarta')->utc();
    // An order placed at $placed (local time), decided at $decided, with dishes out at the given times.
    $this->order = function (string $placed, string $status, ?string $decided = null, array $out = [], ?string $bill = null) use ($at) {
        $order = makeGuestOrder($this->t, $this->table, [
            ['item_id' => $this->sirloin->id, 'qty' => 1, 'option_ids' => [17, 20]],
            ...(array_key_exists('bar', $out) ? [['item_id' => $this->tea->id, 'qty' => 2]] : []),
        ]);
        $order->forceFill(['status' => $status, 'created_at' => $at($placed), 'decided_at' => $decided ? $at($decided) : null])->save();

        $submissionId = $bill ? app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Submission::create([
            'outlet_id' => $this->t['outlet']->id, 'type' => SubmissionType::TableBill, 'status' => SubmissionStatus::from($bill),
            'client_ref' => (string) Str::uuid(), 'payload' => ['guest_order_id' => $order->id],
        ])->id) : null;
        foreach (GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->get() as $line) {
            $time = $out[$line->station] ?? null;
            $line->forceFill(['prepared_at' => $time ? $at($time) : null, 'bill_submission_id' => $time ? $submissionId : null])->save();
        }

        return $order;
    };

    $this->a = ($this->order)('12:00', GuestOrder::CONFIRMED, '12:02', ['dapur' => '12:20', 'bar' => '12:06'], 'sent');
    ($this->order)('12:30', GuestOrder::CONFIRMED, '12:38', ['dapur' => '13:00'], 'failed');
    ($this->order)('13:10', GuestOrder::REJECTED, '13:11');
    ($this->order)('18:00', GuestOrder::CANCELLED, '18:01');
    ($this->order)('19:00', GuestOrder::CONFIRMED, '19:01');
    ($this->order)('20:50', GuestOrder::WAITING);
    // The evening before, just before midnight local time: not on today's report.
    ($this->order)('2026-12-05 23:30', GuestOrder::CONFIRMED, '2026-12-05 23:33');

    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => GuestOrderCancellation::create([
        'outlet_id' => $this->t['outlet']->id, 'guest_order_id' => $this->a->id, 'stage' => 'dapur', 'name' => 'Teh', 'qty' => 1,
        'value' => 6000, 'happened_at' => $at('12:04'),
    ]));
});

it('shows how fast the day\'s table orders were decided, cooked and billed', function () {
    $this->actingAs($this->t['user'])->get('/layanan')->assertOk()
        ->assertInertia(fn ($page) => $page->component('layanan/Index')
            ->where('date', '2026-12-06')
            ->where('report.orders', ['placed' => 6, 'confirmed' => 3, 'rejected' => 1, 'cancelled' => 1, 'waiting' => 1])
            // Decided by the service station (refusals too, not the guest's own cancel): 2, 8, 1 and 1 minutes.
            ->where('report.decide', ['count' => 4, 'median' => 1.5, 'p90' => 8, 'max' => 8, 'slow' => 1])
            ->where('report.stations', [
                ['station' => 'dapur', 'label' => 'Dapur', 'count' => 2, 'median' => 20, 'p90' => 22, 'max' => 22, 'late' => 1, 'not_out' => 1],
                ['station' => 'bar', 'label' => 'Bar', 'count' => 1, 'median' => 4, 'p90' => 4, 'max' => 4, 'late' => 0, 'not_out' => 0],
            ])
            ->where('report.bills', ['sent' => 1, 'pending' => 0, 'failed' => 1])
            ->where('report.cancelled', ['qty' => 1, 'value' => 6000])
            ->where('report.hours', [['hour' => '12', 'orders' => 2], ['hour' => '13', 'orders' => 1], ['hour' => '18', 'orders' => 1],
                ['hour' => '19', 'orders' => 1], ['hour' => '20', 'orders' => 1]])
            ->has('report.list', 6)
            ->where('report.list.0', ['id' => $this->a->id, 'table' => 'Meja 5', 'time' => '12.00', 'status' => 'confirmed',
                'status_label' => 'Dikonfirmasi', 'decide_minutes' => 2, 'out_minutes' => 18, 'all_out' => true,
                'total' => Money::clean(GuestOrder::withoutTenancy()->find($this->a->id)->total)])
            ->where('report.list.4.all_out', false)
            ->where('report.list.4.out_minutes', null)
            ->where('report.list.5.decide_minutes', null));
});

it('shows another day and only the chosen outlet', function () {
    $bali = app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->t['tenant']->id, 'name' => 'Obonk Bali']));

    $this->actingAs($this->t['user'])->get('/layanan?tanggal=2026-12-05')
        ->assertInertia(fn ($page) => $page->where('date', '2026-12-05')->where('report.orders.placed', 1)->where('report.decide.median', 3));
    $this->actingAs($this->t['user'])->get("/layanan?outlet={$bali->id}")
        ->assertInertia(fn ($page) => $page->where('outlet', $bali->id)->where('report.orders.placed', 0)->has('report.list', 0)
            ->where('report.decide', ['count' => 0, 'median' => null, 'p90' => null, 'max' => null, 'slow' => 0]));
});

it('is for back office roles only', function () {
    $this->get('/layanan')->assertRedirect('/login');

    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);
    $this->actingAs($viewer)->get('/layanan')->assertForbidden();
});
