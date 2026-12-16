<?php

namespace App\Shifts;

use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\KitchenTicket;
use App\Models\MenuCategory;
use App\Models\Outlet;
use App\Models\OutletShift;
use App\Models\StaffMember;
use App\Models\TableSession;
use App\Ordering\CashierRecap;
use App\Ordering\KitchenTickets;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The outlet's shift: its manager (staff role lead) opens it when the outlet opens and closes it at the end of the
 * day, from a staff screen. One open shift per outlet. Closing is always allowed; what is still open then (orders not
 * confirmed, dishes not out or not served, dishes the cashier has not copied, tables in use, tickets not printed) is
 * shown to the manager first and kept with the shift for its report (App\BackOffice\ShiftReport).
 */
class OutletShifts
{
    /** How far back unfinished dishes count as still open (older ones were left behind, like on the cashier's recap). */
    public const LOOKBACK_DAYS = CashierRecap::DAYS;

    /** At most this many examples per warning. */
    public const MAX_ITEMS = 30;

    public const WARNINGS = [
        'waiting' => 'Pesanan belum dikonfirmasi',
        'not_out' => 'Menu belum keluar dari dapur/bar',
        'not_served' => 'Menu sudah keluar, belum diantar',
        'cashier' => 'Belum disalin di Rekap kasir',
        'occupied' => 'Meja masih terisi',
        'tickets' => 'Tiket printer belum tercetak',
    ];

    public function __construct(private CashierRecap $recap) {}

    public function current(Outlet $outlet): ?OutletShift
    {
        return OutletShift::with('openedBy:id,name')->where('outlet_id', $outlet->id)->open()->latest('id')->first();
    }

    /**
     * The shift as the staff screens show it: open since when and by whom (null: no shift open).
     *
     * @return array{id: int, since: string, by: ?string}|null
     */
    public function status(Outlet $outlet): ?array
    {
        $shift = $this->current($outlet);

        return $shift ? ['id' => $shift->id, 'since' => self::when($shift->opened_at), 'by' => $shift->openedBy?->name] : null;
    }

    public function open(Outlet $outlet, StaffMember $manager): OutletShift
    {
        try {
            return DB::transaction(function () use ($outlet, $manager) {
                // One manager at a time: a second tap or a second tablet waits here, then finds the shift open.
                Outlet::whereKey($outlet->id)->lockForUpdate()->first();
                if ($open = $this->current($outlet)) {
                    throw $this->alreadyOpen($open);
                }

                return OutletShift::create([
                    'outlet_id' => $outlet->id,
                    'open_outlet_id' => $outlet->id,
                    'opened_at' => now(),
                    'opened_by' => $manager->id,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->alreadyOpen($this->current($outlet));
        }
    }

    /** Closes the outlet's open shift, keeping what was still open then. */
    public function close(Outlet $outlet, StaffMember $manager, ?string $note): OutletShift
    {
        return DB::transaction(function () use ($outlet, $manager, $note) {
            $shift = OutletShift::where('outlet_id', $outlet->id)->open()->lockForUpdate()->latest('id')->first();
            if (! $shift) {
                throw ValidationException::withMessages(['shift' => 'Belum ada shift yang dibuka di outlet ini.']);
            }

            $shift->forceFill([
                'closed_at' => now(),
                'closed_by' => $manager->id,
                'open_outlet_id' => null,
                'close_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'close_warnings' => $this->openItems($outlet),
            ])->save();

            return $shift;
        });
    }

    /**
     * What is still open at the outlet now, for the manager before closing: only kinds with something open.
     *
     * @return array<int, array{key: string, label: string, count: int, items: array<int, string>}>
     */
    public function openItems(Outlet $outlet): array
    {
        $tz = config('app.display_timezone');
        $station = fn (?string $s) => MenuCategory::STATION_LABELS[$s] ?? $s;
        $warnings = [];

        $waiting = GuestOrder::with('table')->where('outlet_id', $outlet->id)->where('status', GuestOrder::WAITING)
            ->orderBy('created_at')->orderBy('id')->get();
        $warnings['waiting'] = [$waiting->count(), $waiting->map(fn (GuestOrder $o) => $o->place().' · masuk '.$o->created_at->timezone($tz)->format('H.i'))];

        $unserved = GuestOrderLine::with('order.table')->where('qty', '>', 0)->whereNull('cancelled_at')->whereNull('served_at')
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $outlet->id)->where('status', GuestOrder::CONFIRMED)
                ->where('decided_at', '>=', now()->subDays(self::LOOKBACK_DAYS)))
            ->orderBy('id')->get();
        $dish = fn (GuestOrderLine $l) => $l->order->place().": {$l->qty}× {$l->name} ({$station($l->station)})";
        $notOut = $unserved->whereNull('prepared_at');
        $notServed = $unserved->whereNotNull('prepared_at');
        $warnings['not_out'] = [(int) $notOut->sum('qty'), $notOut->map($dish)];
        $warnings['not_served'] = [(int) $notServed->sum('qty'), $notServed->map($dish)];

        $tables = collect($this->recap->tables($outlet));
        $warnings['cashier'] = [$tables->count(), $tables->map(function (array $t) {
            $enter = collect($t['lines'])->sum('enter');
            $remove = collect($t['lines'])->sum('remove');

            return $t['table'].': '.implode(', ', array_filter([
                $enter ? "{$enter} porsi belum dimasukkan" : null,
                $remove ? "{$remove} porsi belum dihapus" : null,
            ]));
        })];

        $occupied = TableSession::with('table')->where('outlet_id', $outlet->id)->open()->orderBy('opened_at')->get();
        $warnings['occupied'] = [$occupied->count(), $occupied->map(fn (TableSession $s) => $s->table->label().' · sejak '.self::when($s->opened_at))];

        $tickets = KitchenTicket::where('outlet_id', $outlet->id)->whereNull('printed_at')
            ->where('created_at', '>=', now()->subHours(KitchenTickets::KEEP_HOURS))
            ->selectRaw('station, count(*) as n')->groupBy('station')->get();
        $warnings['tickets'] = [(int) $tickets->sum('n'), $tickets->map(fn ($t) => "{$station($t->station)}: {$t->n} tiket")];

        return collect($warnings)->filter(fn ($w) => $w[0] > 0)
            ->map(fn ($w, $key) => ['key' => $key, 'label' => self::WARNINGS[$key], 'count' => $w[0], 'items' => $this->items($w[1])])
            ->values()->all();
    }

    /** "10.02" today, "16/12 10.02" on another day (a shift left open overnight). */
    public static function when(CarbonInterface $at): string
    {
        $tz = config('app.display_timezone');
        $local = $at->copy()->timezone($tz);

        return $local->isSameDay(now($tz)) ? $local->format('H.i') : $local->format('d/m H.i');
    }

    /** @return array<int, string> */
    private function items(Collection $items): array
    {
        $list = $items->values()->take(self::MAX_ITEMS)->all();
        if ($items->count() > self::MAX_ITEMS) {
            $list[] = 'dan '.($items->count() - self::MAX_ITEMS).' lainnya';
        }

        return $list;
    }

    private function alreadyOpen(?OutletShift $open): ValidationException
    {
        return ValidationException::withMessages(['shift' => $open
            ? 'Shift sudah dibuka sejak '.self::when($open->opened_at).' oleh '.($open->openedBy?->name ?? 'kepala outlet').'. Tutup dulu sebelum membuka shift baru.'
            : 'Shift sudah dibuka. Muat ulang layar.']);
    }
}
