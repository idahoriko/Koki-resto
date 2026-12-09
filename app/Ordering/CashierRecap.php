<?php

namespace App\Ordering;

use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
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
 * Per table, the dishes still to enter (qty above cashier_qty) and the portions cancelled after they were entered
 * (cashier_qty above qty), until the cashier marks them done. The cashier always says how many portions are now on
 * their bill, as the screen showed them, so a cancellation in between comes back as something to remove.
 */
class CashierRecap
{
    /** How far back the recap looks for orders still to copy. */
    public const DAYS = 2;

    /** @return array<int, array<string, mixed>> tables with dishes to enter or remove, the oldest order first */
    public function tables(Outlet $outlet): array
    {
        $lines = $this->manualLines($outlet)
            ->whereHas('order', fn ($q) => $q->where('decided_at', '>=', now()->subDays(self::DAYS)))
            ->whereRaw('qty <> coalesce(cashier_qty, 0)')
            ->get()
            ->sortBy(fn (GuestOrderLine $l) => [$l->order->decided_at->timestamp, $l->guest_order_id, $l->id]);
        $reasons = $this->reasons($lines->filter(fn (GuestOrderLine $l) => (int) $l->cashier_qty > $l->qty));
        $tz = config('app.display_timezone');

        return $lines->groupBy('order.dining_table_id')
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
                        'enter' => max(0, $l->qty - $have),
                        'remove' => max(0, $have - $l->qty),
                        'out' => $l->prepared_at !== null,
                        'time' => $l->order->decided_at->timezone($tz)->format('H.i'),
                        'reason' => $have > $l->qty ? ($reasons[$l->id] ?? 'Dibatalkan') : null,
                    ];
                })->values();
                $first = $group->first()->order;

                return [
                    'key' => $first->dining_table_id,
                    'table' => $first->table->label(),
                    'since' => $first->decided_at->toIso8601String(),
                    'guest' => $first->customer_name,
                    'total' => Money::clean($items->sum(fn ($i) => $i['unit'] * $i['enter'])),
                    'lines' => $items->all(),
                ];
            })->values()->all();
    }

    /**
     * Orders the cashier entered today, newest first, with what is on the cashier's bill now (for the end-of-shift
     * check against the cashier's sales), and the day's count and total.
     *
     * @return array{orders: array<int, array<string, mixed>>, today: array{orders: int, total: int|float}}
     */
    public function entered(Outlet $outlet, int $limit = 60): array
    {
        $tz = config('app.display_timezone');
        $orders = GuestOrder::with(['table', 'lines' => fn ($q) => $q->where('cashier_qty', '>', 0)])
            ->where('outlet_id', $outlet->id)->where('status', GuestOrder::CONFIRMED)->where('manual_bill', true)
            ->whereHas('lines', fn ($q) => $q->where('cashier_entered_at', '>=', now($tz)->startOfDay()->utc()))
            ->latest('decided_at')->latest('id')->get();
        $names = StaffMember::whereIn('id', $orders->flatMap->lines->pluck('cashier_entered_by')->filter()->unique())->pluck('name', 'id');
        $total = fn (GuestOrder $o) => Money::clean($o->lines->sum(fn (GuestOrderLine $l) => $l->display_price * $l->cashier_qty));

        return [
            'orders' => $orders->take($limit)->map(fn (GuestOrder $o) => [
                'id' => $o->id,
                'table' => $o->table->label(),
                'time' => $o->decided_at->timezone($tz)->format('H.i'),
                'guest' => $o->customer_name,
                'by' => $names[$o->lines->sortByDesc('cashier_entered_at')->first()?->cashier_entered_by] ?? null,
                'lines' => $o->lines->map(fn (GuestOrderLine $l) => "{$l->cashier_qty}× {$l->name}"
                    .($l->options ? ' ('.implode(', ', array_map(fn ($opt) => $opt['value'], $l->options)).')' : ''))->values()->all(),
                'total' => $total($o),
            ])->values()->all(),
            'today' => ['orders' => $orders->count(), 'total' => Money::clean($orders->sum($total))],
        ];
    }

    /** How many tables have something to enter or remove (for the staff home screen). */
    public function waitingTables(Outlet $outlet): int
    {
        return $this->manualLines($outlet)
            ->whereHas('order', fn ($q) => $q->where('decided_at', '>=', now()->subDays(self::DAYS)))
            ->whereRaw('qty <> coalesce(cashier_qty, 0)')
            ->get()->pluck('order.dining_table_id')->unique()->count();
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
                    $entered[$line->order->table->label()][] = ($now - $have)."× {$line->name}";
                } elseif ($now < $have) {
                    $removed[$line->order->table->label()][] = ($have - $now)."× {$line->name}";
                }
                $line->save();
            }

            $say = fn (array $byTable, string $what) => collect($byTable)->map(fn ($list, $table) => "{$table}: ".implode(', ', $list)." {$what}.");
            $notice = $say($entered, 'sudah dimasukkan ke kasir')->merge($say($removed, 'sudah dihapus dari kasir'))->implode(' ');

            return $notice ?: 'Tidak ada yang berubah.';
        });
    }

    /** Lines of the outlet's confirmed orders billed by hand. */
    private function manualLines(Outlet $outlet): Builder
    {
        return GuestOrderLine::with('order.table')->whereHas('order', fn ($q) => $q->where('outlet_id', $outlet->id)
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
