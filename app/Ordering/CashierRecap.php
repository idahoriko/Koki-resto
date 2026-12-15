<?php

namespace App\Ordering;

use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\StaffMember;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The cashier's recap for orders billed by hand (GuestOrder::manual_bill): while an outlet's cashier is not on
 * Odoo 20 (Obonk Solo on Odoo 12 until 1 Jan 2027), the cashier copies confirmed QR orders into their own cashier.
 *
 * Per table, the dishes served (a waiter tapped "Diantar" on the Siap saji screen) still to enter (qty above
 * cashier_qty), and the portions cancelled after they were entered (cashier_qty above qty, served or not), until the
 * cashier marks them done. A dish confirmed or out of the kitchen but not at the table yet is not the cashier's. The cashier always says how many portions are now on
 * their bill, as the screen showed them, so a cancellation in between comes back as something to remove.
 *
 * Each dish belongs to the cashier of its station (COUNTERS): at Obonk Solo, Senyawa's dishes (barista and pastry)
 * go to Senyawa's own cashier, apart from Obonk's (kitchen and bar). The recap screen shows one cashier at a time.
 */
class CashierRecap
{
    /** How far back the recap looks for orders still to copy. */
    public const DAYS = 2;

    /** The cashiers that bill an outlet's dishes, by the stations the dishes go to (MenuCategory::STATIONS). */
    public const COUNTERS = [
        'obonk' => ['label' => 'Kasir Obonk', 'stations' => ['dapur', 'bar']],
        'senyawa' => ['label' => 'Kasir Senyawa', 'stations' => ['barista', 'pastry']],
    ];

    /** The cashier of a dish of this station (the first cashier for an unknown station). */
    public static function counterOf(?string $station): string
    {
        foreach (self::COUNTERS as $key => $counter) {
            if (in_array($station, $counter['stations'], true)) {
                return $key;
            }
        }

        return array_key_first(self::COUNTERS);
    }

    /**
     * The cashiers the outlet's menu uses (the first always), for the cashier to pick theirs.
     *
     * @return array<int, array{key: string, label: string}>
     */
    public function counters(Outlet $outlet): array
    {
        return collect(self::COUNTERS)
            ->filter(fn ($counter, $key) => $key === array_key_first(self::COUNTERS)
                || MenuItem::where('outlet_id', $outlet->id)->where('active', true)
                    ->whereHas('category', fn ($q) => $q->whereIn('station', $counter['stations']))->exists())
            ->map(fn ($counter, $key) => ['key' => $key, 'label' => $counter['label']])
            ->values()->all();
    }

    /** @return array<int, array<string, mixed>> tables with dishes to enter or remove, the oldest order first */
    public function tables(Outlet $outlet): array
    {
        $lines = $this->toCopy($outlet)->get()
            ->sortBy(fn (GuestOrderLine $l) => [$l->order->decided_at->timestamp, $l->guest_order_id, $l->id]);
        $reasons = $this->reasons($lines->filter(fn (GuestOrderLine $l) => (int) $l->cashier_qty > $l->qty));
        $tz = config('app.display_timezone');

        // One group per bill: guests at one table paying apart have their own (TableOccupancy).
        return $lines->groupBy(fn (GuestOrderLine $l) => $l->order->table_bill_id ? "b{$l->order->table_bill_id}" : "t{$l->order->dining_table_id}")
            ->map(function (Collection $group) use ($reasons, $tz) {
                $items = $group->map(function (GuestOrderLine $l) use ($reasons, $tz) {
                    $have = (int) $l->cashier_qty;

                    return [
                        'id' => $l->id,
                        'name' => $l->name,
                        'options' => array_map(fn ($opt) => $opt['value'], $l->options ?? []),
                        'note' => $l->note,
                        'unit' => Money::clean($l->display_price),
                        'qty' => $l->qty,
                        'enter' => $l->served_at ? max(0, $l->qty - $have) : 0,
                        'remove' => max(0, $have - $l->qty),
                        'served' => $l->served_at?->timezone($tz)->format('H.i'),
                        'time' => $l->order->decided_at->timezone($tz)->format('H.i'),
                        'reason' => $have > $l->qty ? ($reasons[$l->id] ?? 'Dibatalkan') : null,
                        'counter' => self::counterOf($l->station),
                    ];
                })->values();
                $first = $group->first()->order;
                $bill = $first->bill;
                $split = $bill && ($bill->number > 1 || $bill->session->bills()->count() > 1);

                return [
                    'key' => $bill ? "b{$bill->id}" : "t{$first->dining_table_id}",
                    'table' => $first->table->label().($split && ! $first->table->takeaway ? " · {$bill->label()}" : ''),
                    'since' => $first->decided_at->toIso8601String(),
                    // An ojol order: the cashier enters it with that platform's pricelist.
                    'channel' => $first->channel ? $first->table->label() : null,
                    'guest' => $group->pluck('order.customer_name')->filter()->unique()->implode(', ') ?: null,
                    'lines' => $items->all(),
                ];
            })->values()->all();
    }

    /**
     * Per cashier, the orders entered today, newest first, with what is on that cashier's bill now (for the
     * end-of-shift check against the cashier's own sales), and the day's count and total.
     *
     * @return array<string, array{orders: array<int, array<string, mixed>>, today: array{orders: int, total: int|float}}>
     */
    public function entered(Outlet $outlet, int $limit = 60): array
    {
        $tz = config('app.display_timezone');
        $orders = GuestOrder::with(['table', 'lines' => fn ($q) => $q->where('cashier_qty', '>', 0)])
            ->where('outlet_id', $outlet->id)->where('status', GuestOrder::CONFIRMED)->where('manual_bill', true)
            ->whereHas('lines', fn ($q) => $q->where('cashier_entered_at', '>=', now($tz)->startOfDay()->utc()))
            ->latest('decided_at')->latest('id')->get();
        $names = StaffMember::whereIn('id', $orders->flatMap->lines->pluck('cashier_entered_by')->filter()->unique())->pluck('name', 'id');
        $total = fn (Collection $lines) => Money::clean($lines->sum(fn (GuestOrderLine $l) => $l->display_price * $l->cashier_qty));

        return collect(self::COUNTERS)->map(function ($counter, $key) use ($orders, $names, $total, $tz, $limit) {
            // Each order with only this cashier's dishes; orders without any are not theirs.
            $mine = $orders->map(fn (GuestOrder $o) => [$o, $o->lines->filter(fn (GuestOrderLine $l) => self::counterOf($l->station) === $key)])
                ->filter(fn ($pair) => $pair[1]->isNotEmpty())->values();

            return [
                'orders' => $mine->take($limit)->map(fn ($pair) => [
                    'id' => $pair[0]->id,
                    'table' => $pair[0]->place(),
                    'time' => $pair[0]->decided_at->timezone($tz)->format('H.i'),
                    'channel' => $pair[0]->channel ? $pair[0]->table->label() : null,
                    'guest' => $pair[0]->table->takeaway ? null : $pair[0]->customer_name,
                    'by' => $names[$pair[1]->sortByDesc('cashier_entered_at')->first()?->cashier_entered_by] ?? null,
                    'lines' => $pair[1]->map(fn (GuestOrderLine $l) => "{$l->cashier_qty}× {$l->name}"
                        .($l->options ? ' ('.implode(', ', array_map(fn ($opt) => $opt['value'], $l->options)).')' : ''))->values()->all(),
                    'total' => $total($pair[1]),
                ])->all(),
                'today' => ['orders' => $mine->count(), 'total' => Money::clean($mine->sum(fn ($pair) => $total($pair[1])))],
            ];
        })->all();
    }

    /** How many tables have something to enter or remove (for the staff home screen). */
    public function waitingTables(Outlet $outlet): int
    {
        return $this->toCopy($outlet)->get()->map(fn (GuestOrderLine $l) => $l->order->table_bill_id ? "b{$l->order->table_bill_id}" : "t{$l->order->dining_table_id}")->unique()->count();
    }

    /**
     * The cashier says how many portions of each line are now on their bill.
     *
     * @param  array<int, array{id: int, qty: int}>  $entries
     * @return string what changed, for the notice
     */
    public function record(Outlet $outlet, StaffMember $staff, array $entries): string
    {
        return DB::transaction(function () use ($outlet, $staff, $entries) {
            $ids = array_values(array_unique(array_map(fn ($e) => (int) $e['id'], $entries)));
            $lines = $this->manualLines($outlet)->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
            if ($lines->count() !== count($ids)) {
                return 'Menu itu sudah tidak ada di rekap. Muat ulang layar.';
            }

            $entered = $removed = [];
            foreach (array_values($entries) as $i => $entry) {
                $line = $lines[(int) $entry['id']];
                $have = (int) $line->cashier_qty;
                $now = (int) $entry['qty'];
                $max = max($line->qty, $have);
                if ($now > $max) {
                    throw ValidationException::withMessages(["lines.$i.qty" => "{$line->name} paling banyak {$max} porsi. Muat ulang layar."]);
                }
                if ($now === $have && $line->cashier_qty !== null) {
                    continue;
                }

                $line->cashier_qty = $now;
                if ($now > $have) {
                    $line->cashier_entered_at = now();
                    $line->cashier_entered_by = $staff->id;
                    $entered[$line->order->place()][] = ($now - $have)."× {$line->name}";
                } elseif ($now < $have) {
                    $removed[$line->order->place()][] = ($have - $now)."× {$line->name}";
                }
                $line->save();
            }

            $say = fn (array $byTable, string $what) => collect($byTable)->map(fn ($list, $table) => "{$table}: ".implode(', ', $list)." {$what}.");
            $notice = $say($entered, 'sudah dimasukkan ke kasir')->merge($say($removed, 'sudah dihapus dari kasir'))->implode(' ');

            return $notice ?: 'Tidak ada yang berubah.';
        });
    }

    /** Lines the cashier still has to enter (served) or remove (cancelled after they were entered), recent orders. */
    private function toCopy(Outlet $outlet): Builder
    {
        return $this->manualLines($outlet)
            ->whereHas('order', fn ($q) => $q->where('decided_at', '>=', now()->subDays(self::DAYS)))
            ->where(fn ($q) => $q->where(fn ($s) => $s->whereNotNull('served_at')->whereRaw('qty > coalesce(cashier_qty, 0)'))
                ->orWhereRaw('coalesce(cashier_qty, 0) > qty'));
    }

    /** Lines of the outlet's confirmed orders billed by hand. */
    private function manualLines(Outlet $outlet): Builder
    {
        return GuestOrderLine::with(['order.table', 'order.bill.session'])->whereHas('order', fn ($q) => $q->where('outlet_id', $outlet->id)
            ->where('status', GuestOrder::CONFIRMED)->where('manual_bill', true));
    }

    /** @return array<int, string> why the last portions of each line were cancelled, as the cashier reads it */
    private function reasons(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }
        $label = ['dapur' => 'Dibatalkan dapur', 'kasir' => 'Dibatalkan di tagihan'];

        return GuestOrderCancellation::whereIn('guest_order_line_id', $lines->modelKeys())->orderBy('id')->get()
            ->mapWithKeys(fn (GuestOrderCancellation $c) => [$c->guest_order_line_id => ($label[$c->stage] ?? 'Dibatalkan').": {$c->reason}"])
            ->all();
    }
}
