<?php

namespace App\Shifts;

use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\KitchenTicket;
use App\Models\OutletShift;
use App\Ordering\CashierRecap;
use App\Ordering\ChannelPrices;
use App\Ordering\KitchenTickets;
use App\Support\MinuteStats;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The report of one outlet shift, from when it was opened until it was closed (until now while it is open), counted
 * from what the app already keeps. For the manager before going home (staff screen) and for back office (/shift):
 *
 * - orders from the QR placed during the shift, per status;
 * - sales per cashier (CashierRecap::COUNTERS: Obonk = kitchen and bar, Senyawa = barista and pastry), apart for
 *   tables, take away and each ojol platform. An order billed by hand counts the portions the cashier entered
 *   (cashier_qty); one billed to the Odoo cashier counts the portions served. Prices as the guest saw them;
 * - cancellations during the shift per stage;
 * - minutes until the service station confirmed, until dishes were out of the kitchen or bar, until served;
 * - what was still open at closing (OutletShifts::openItems), dishes not finished first;
 * - kitchen ticket printing: tickets late, not printed, reprinted.
 */
class ShiftReport
{
    public const GROUP_TABLE = 'meja';

    public const GROUP_TAKEAWAY = 'takeaway';

    public function __construct(private OutletShifts $shifts) {}

    public function for(OutletShift $shift): array
    {
        $tz = config('app.display_timezone');
        // Copies in UTC, as kept: formatting below must not move them to local time.
        $from = $shift->opened_at->copy()->utc();
        $to = ($shift->closed_at ?? now())->copy()->utc();
        $shift->loadMissing(['outlet:id,name', 'openedBy:id,name', 'closedBy:id,name']);

        $orders = GuestOrder::with(['table', 'lines'])->where('outlet_id', $shift->outlet_id)
            ->where('created_at', '>=', $from)->where('created_at', '<=', $to)
            ->orderBy('created_at')->orderBy('id')->get();
        $confirmed = $orders->where('status', GuestOrder::CONFIRMED);
        $lines = $confirmed->flatMap(fn (GuestOrder $o) => $o->lines->each->setRelation('order', $o));
        $warnings = $shift->isOpen() ? $this->shifts->openItems($shift->outlet) : ($shift->close_warnings ?? []);

        return [
            'id' => $shift->id,
            'outlet' => $shift->outlet?->name,
            'open' => $shift->isOpen(),
            'opened_at' => $from->copy()->timezone($tz)->format('d/m/Y H.i'),
            'opened_by' => $shift->openedBy?->name,
            'closed_at' => $shift->closed_at?->copy()->timezone($tz)->format('d/m/Y H.i'),
            'closed_by' => $shift->closedBy?->name,
            'hours' => round($from->diffInMinutes($to) / 60, 1),
            'note' => $shift->close_note,
            'orders' => [
                'placed' => $orders->count(),
                'confirmed' => $confirmed->count(),
                'rejected' => $orders->where('status', GuestOrder::REJECTED)->count(),
                'cancelled' => $orders->where('status', GuestOrder::CANCELLED)->count(),
                'waiting' => $orders->where('status', GuestOrder::WAITING)->count(),
            ],
            'sales' => $this->sales($lines),
            'cancelled' => $this->cancelled($shift, $from, $to),
            'times' => [
                'decide' => MinuteStats::of($orders->filter(fn (GuestOrder $o) => $o->decided_at && in_array($o->status, [GuestOrder::CONFIRMED, GuestOrder::REJECTED], true))
                    ->map(fn (GuestOrder $o) => MinuteStats::between($o->created_at, $o->decided_at))->values()),
                'out' => MinuteStats::of($lines->filter(fn (GuestOrderLine $l) => $l->prepared_at && $l->qty > 0)
                    ->map(fn (GuestOrderLine $l) => MinuteStats::between($l->order->decided_at, $l->prepared_at))->values()),
                'served' => MinuteStats::of($lines->filter(fn (GuestOrderLine $l) => $l->served_at && $l->qty > 0)
                    ->map(fn (GuestOrderLine $l) => MinuteStats::between($l->order->decided_at, $l->served_at))->values()),
            ],
            // Dishes not finished when the shift was closed (while open: now).
            'unfinished' => collect($warnings)->whereIn('key', ['not_out', 'not_served'])->values()->all(),
            'warnings' => $warnings,
            'printer' => $this->printer($shift, $from, $to),
        ];
    }

    /**
     * @param  Collection<int, GuestOrderLine>  $lines  dishes of the shift's confirmed orders
     */
    private function sales(Collection $lines): array
    {
        $sold = $lines->map(function (GuestOrderLine $l) {
            $portions = $l->order->manual_bill ? (int) $l->cashier_qty : ($l->served_at ? max(0, $l->qty) : 0);

            return [
                'order' => $l->guest_order_id,
                'counter' => CashierRecap::counterOf($l->station),
                'group' => self::groupOf($l->order->getRelationValue('table')),
                'portions' => $portions,
                'value' => $l->display_price * $portions,
            ];
        })->filter(fn ($s) => $s['portions'] > 0);

        $groups = [self::GROUP_TABLE => 'Meja', self::GROUP_TAKEAWAY => 'Take Away', ...ChannelPrices::CHANNELS];
        $counters = collect(CashierRecap::COUNTERS)
            ->filter(fn ($c, $key) => $key === array_key_first(CashierRecap::COUNTERS) || $sold->contains('counter', $key))
            ->map(function ($counter, $key) use ($sold, $groups) {
                $mine = $sold->where('counter', $key);

                return [
                    'key' => $key,
                    'label' => $counter['label'],
                    'orders' => $mine->pluck('order')->unique()->count(),
                    'portions' => (int) $mine->sum('portions'),
                    'total' => Money::clean($mine->sum('value')),
                    'groups' => collect($groups)->map(fn ($label, $group) => [$label, $group, $mine->where('group', $group)])
                        ->filter(fn ($g) => $g[2]->isNotEmpty())
                        ->map(fn ($g) => [
                            'key' => $g[1],
                            'label' => $g[0],
                            'orders' => $g[2]->pluck('order')->unique()->count(),
                            'portions' => (int) $g[2]->sum('portions'),
                            'total' => Money::clean($g[2]->sum('value')),
                        ])->values()->all(),
                ];
            })->values()->all();

        return ['total' => Money::clean($sold->sum('value')), 'portions' => (int) $sold->sum('portions'), 'counters' => $counters];
    }

    /** Tables, take away, or the ojol platform. */
    public static function groupOf(?DiningTable $table): string
    {
        if ($table?->channel) {
            return $table->channel;
        }

        return $table?->takeaway ? self::GROUP_TAKEAWAY : self::GROUP_TABLE;
    }

    private function cancelled(OutletShift $shift, CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = GuestOrderCancellation::where('outlet_id', $shift->outlet_id)
            ->where('happened_at', '>=', $from)->where('happened_at', '<=', $to)->get(['stage', 'qty', 'value']);

        return [
            'qty' => (int) $rows->sum('qty'),
            'value' => Money::clean($rows->sum('value')),
            'stages' => collect(GuestOrderCancellation::STAGES)
                ->filter(fn ($label, $stage) => $rows->contains('stage', $stage))
                ->map(fn ($label, $stage) => [
                    'stage' => $stage,
                    'label' => $label,
                    'qty' => (int) $rows->where('stage', $stage)->sum('qty'),
                    'value' => Money::clean($rows->where('stage', $stage)->sum('value')),
                ])->values()->all(),
        ];
    }

    /** Kitchen and bar tickets made during the shift: how they printed (null: the outlet printed none). */
    private function printer(OutletShift $shift, CarbonInterface $from, CarbonInterface $to): ?array
    {
        $tickets = KitchenTicket::where('outlet_id', $shift->outlet_id)
            ->where('created_at', '>=', $from)->where('created_at', '<=', $to)->get(['kind', 'created_at', 'printed_at', 'payload']);
        if ($tickets->isEmpty()) {
            return null;
        }
        $waits = $tickets->whereNotNull('printed_at')->map(fn (KitchenTicket $t) => max(0, $t->created_at->diffInSeconds($t->printed_at, false)));

        return [
            'tickets' => $tickets->count(),
            // Reprints with the manager's PIN, and tickets printed again after a printer drop.
            'reprints' => $tickets->filter(fn (KitchenTicket $t) => $t->kind === 'reprint' || isset($t->payload['again_of']))->count(),
            'cancels' => $tickets->where('kind', 'cancel')->count(),
            'unprinted' => $tickets->whereNull('printed_at')->count(),
            // Printed later than the service station waits before it warns.
            'late' => $waits->filter(fn ($s) => $s > KitchenTickets::LATE_SECONDS)->count(),
            'slowest_seconds' => $waits->isEmpty() ? null : (int) round($waits->max()),
        ];
    }
}
