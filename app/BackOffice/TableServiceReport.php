<?php

namespace App\BackOffice;

use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\MenuCategory;
use App\Models\Outlet;
use App\Models\Submission;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How fast table orders from the QR were served on one day (local time), for one outlet or all: how many came in and
 * how they ended, minutes until the service station decided, minutes per dish in the kitchen and at the bar (from
 * confirmation until marked out), bills sent to the Odoo cashier, cancellations, orders per hour, and the orders
 * themselves. Orders count on the day they were placed; cancellations on the day they happened.
 */
class TableServiceReport
{
    /** Waiting longer than this for the service station counts as slow (the station screen turns red at 10). */
    public const SLOW_DECIDE_MINUTES = 5;

    /** A dish this long in the kitchen or at the bar counts as late (the kitchen screen turns red at 20). */
    public const LATE_MINUTES = 20;

    public const STATION_LABELS = MenuCategory::STATION_LABELS;

    public const STATUS_LABELS = [
        GuestOrder::WAITING => 'Menunggu',
        GuestOrder::CONFIRMED => 'Dikonfirmasi',
        GuestOrder::REJECTED => 'Ditolak',
        GuestOrder::CANCELLED => 'Dibatalkan tamu',
    ];

    public function for(?Outlet $outlet, CarbonImmutable $day): array
    {
        $tz = config('app.display_timezone');
        $orders = GuestOrder::with(['table', 'lines'])
            ->when($outlet, fn ($q) => $q->where('outlet_id', $outlet->id))
            ->where('created_at', '>=', $day->utc())->where('created_at', '<', $day->addDay()->utc())
            ->orderBy('created_at')->orderBy('id')
            ->get();
        $confirmed = $orders->where('status', GuestOrder::CONFIRMED);
        $decided = $orders->filter(fn (GuestOrder $o) => $o->decided_at && in_array($o->status, [GuestOrder::CONFIRMED, GuestOrder::REJECTED], true));
        $lines = $confirmed->flatMap(fn (GuestOrder $o) => $o->lines->map(fn (GuestOrderLine $l) => [$o, $l]));

        $decideMinutes = $decided->map(fn (GuestOrder $o) => $this->minutes($o->created_at, $o->decided_at));

        return [
            'orders' => [
                'placed' => $orders->count(),
                'confirmed' => $confirmed->count(),
                'rejected' => $orders->where('status', GuestOrder::REJECTED)->count(),
                'cancelled' => $orders->where('status', GuestOrder::CANCELLED)->count(),
                'waiting' => $orders->where('status', GuestOrder::WAITING)->count(),
            ],
            'decide' => [...$this->stats($decideMinutes), 'slow' => $decideMinutes->filter(fn ($m) => $m > self::SLOW_DECIDE_MINUTES)->count()],
            // Kitchen and bar always; barista and pastry (Senyawa) on days they had dishes.
            'stations' => collect(MenuCategory::STATIONS)
                ->filter(fn (string $s) => in_array($s, ['dapur', 'bar'], true) || $lines->contains(fn ($pair) => $pair[1]->station === $s))
                ->map(function (string $station) use ($lines) {
                    $mine = $lines->filter(fn ($pair) => $pair[1]->station === $station);
                    $out = $mine->filter(fn ($pair) => $pair[1]->prepared_at)
                        ->map(fn ($pair) => $this->minutes($pair[0]->decided_at, $pair[1]->prepared_at));

                    return [
                        'station' => $station,
                        'label' => self::STATION_LABELS[$station] ?? $station,
                        ...$this->stats($out),
                        'late' => $out->filter(fn ($m) => $m >= self::LATE_MINUTES)->count(),
                        'not_out' => $mine->filter(fn ($pair) => ! $pair[1]->prepared_at && ! $pair[1]->cancelled_at && $pair[1]->qty > 0)->count(),
                    ];
                })->values()->all(),
            'bills' => $this->bills($lines->map(fn ($pair) => $pair[1]->bill_submission_id)->filter()->unique()),
            'cancelled' => $this->cancelled($outlet, $day),
            'hours' => $orders->groupBy(fn (GuestOrder $o) => $o->created_at->timezone($tz)->format('H'))
                ->map(fn ($group, $hour) => ['hour' => (string) $hour, 'orders' => $group->count()])
                ->sortKeys()->values()->all(),
            'list' => $orders->map(fn (GuestOrder $o) => $this->row($o, $tz))->values()->all(),
        ];
    }

    /** @param  Collection<int, float>  $minutes */
    private function stats(Collection $minutes): array
    {
        $sorted = $minutes->sort()->values();
        $n = $sorted->count();
        if ($n === 0) {
            return ['count' => 0, 'median' => null, 'p90' => null, 'max' => null];
        }

        $median = $n % 2 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2;

        return [
            'count' => $n,
            'median' => $this->round($median),
            // Nearest rank: nine in ten orders were at or below this.
            'p90' => $this->round($sorted[(int) ceil(0.9 * $n) - 1]),
            'max' => $this->round($sorted->last()),
        ];
    }

    /** @param  Collection<int, string>  $ids */
    private function bills(Collection $ids): array
    {
        $statuses = Submission::where('type', SubmissionType::TableBill)->whereIn('id', $ids->all())->pluck('status');

        return [
            'sent' => $statuses->filter(fn ($s) => $s === SubmissionStatus::Sent)->count(),
            'pending' => $statuses->filter(fn ($s) => $s === SubmissionStatus::Pending)->count(),
            'failed' => $statuses->filter(fn ($s) => $s === SubmissionStatus::Failed)->count(),
        ];
    }

    private function cancelled(?Outlet $outlet, CarbonImmutable $day): array
    {
        $rows = GuestOrderCancellation::query()
            ->when($outlet, fn ($q) => $q->where('outlet_id', $outlet->id))
            ->where('happened_at', '>=', $day->utc())->where('happened_at', '<', $day->addDay()->utc())
            ->get(['qty', 'value']);

        return ['qty' => (int) $rows->sum('qty'), 'value' => Money::clean($rows->sum('value'))];
    }

    private function row(GuestOrder $order, string $tz): array
    {
        $dishes = $order->lines->filter(fn (GuestOrderLine $l) => ! $l->cancelled_at && $l->qty > 0);
        $allOut = $order->status === GuestOrder::CONFIRMED && $dishes->isNotEmpty() && $dishes->every(fn (GuestOrderLine $l) => $l->prepared_at);
        $decided = $order->decided_at && $order->status !== GuestOrder::CANCELLED;

        return [
            'id' => $order->id,
            'table' => $order->table?->label(),
            'time' => $order->created_at->timezone($tz)->format('H.i'),
            'status' => $order->status,
            'status_label' => self::STATUS_LABELS[$order->status] ?? $order->status,
            'decide_minutes' => $decided ? $this->minutes($order->created_at, $order->decided_at) : null,
            // Until the last dish came out, counted from confirmation like the kitchen screen's timer.
            'out_minutes' => $allOut ? $this->minutes($order->decided_at, $dishes->max('prepared_at')) : null,
            'all_out' => $allOut,
            'total' => Money::clean($order->total),
        ];
    }

    private function minutes($from, $to): float
    {
        return $this->round(max(0, $from->diffInSeconds($to, false)) / 60);
    }

    private function round(float $minutes): float|int
    {
        $r = round($minutes, 1);

        return $r == (int) $r ? (int) $r : $r;
    }
}
