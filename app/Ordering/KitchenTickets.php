<?php

namespace App\Ordering;

use App\Models\Device;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\KitchenTicket;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\StaffMember;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kitchen and bar tickets on Bluetooth receipt printers, for outlets that print instead of using the kitchen and bar
 * screens (Outlet::kitchen_tickets). A confirmed order makes one ticket per station; a printer device
 * (Device::print_stations, page /staf/printer) fetches the tickets of its stations, prints them in the browser and
 * says so. Nothing is lost while a printer is off: the ticket waits here, and the service station sees it waiting.
 *
 * Portions cancelled before they are served print a cancel ticket; the service station can reprint an order.
 */
class KitchenTickets
{
    /** A ticket waiting longer than this, or a printer page silent longer than this, shows on the service station. */
    public const LATE_SECONDS = 45;

    /** A printer back within this many seconds (connected again by the page) is not reported. */
    public const DROP_SECONDS = 20;

    /** Older tickets are not printed any more (a device off all day does not print yesterday's orders). */
    public const KEEP_HOURS = 6;

    /**
     * A ticket sent to a printer just before it dropped may never have come out: the printer page offers to print it
     * again, without the manager's PIN, for this many minutes after it was printed.
     */
    public const AGAIN_MINUTES = 15;

    /** The order was just confirmed (in DecideGuestOrder's transaction): one ticket per station. */
    public function confirmed(GuestOrder $order): void
    {
        $this->make($order, 'order', $order->lines()->where('qty', '>', 0)->whereNull('cancelled_at')->get());
    }

    /** Portions cancelled before the dish reached the table: the station stops making them. */
    public function cancelled(GuestOrderLine $line, int $qty, string $reason): void
    {
        $order = $line->order;
        if (! $order->kitchen_tickets || $line->served_at !== null) {
            return;
        }
        $copy = (clone $line)->forceFill(['qty' => $qty]);
        $this->make($order, 'cancel', collect([$copy]), $reason);
    }

    /**
     * The dishes of the order not served yet, again (a ticket lost, a printer jammed).
     *
     * @return int tickets made (0: everything is served or cancelled)
     */
    /**
     * The order's dishes not served yet printed again, on one station or all, approved by the outlet's manager
     * (whose name goes on the ticket).
     */
    public function reprint(GuestOrder $order, StaffMember $manager, ?string $station = null): int
    {
        $lines = $order->lines()->where('qty', '>', 0)->whereNull('cancelled_at')->whereNull('served_at')
            ->when($station, fn ($q) => $q->where('station', $station))->get();

        return $this->make($order, 'reprint', $lines, approved: $manager->name);
    }

    /**
     * The device's recent tickets, newest first, one per order and station: what its staff may print again.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function recent(Device $device): Collection
    {
        return KitchenTicket::where('outlet_id', $device->outlet_id)->whereIn('station', $device->print_stations ?? [])
            ->where('kind', 'order')->where('created_at', '>=', now()->subHours(self::KEEP_HOURS))
            ->with(['order.lines' => fn ($q) => $q->where('qty', '>', 0)->whereNull('cancelled_at')->whereNull('served_at')])
            ->latest('id')->limit(40)->get()
            ->unique(fn (KitchenTicket $t) => $t->guest_order_id.'-'.$t->station)
            ->map(fn (KitchenTicket $t) => [
                'order_id' => $t->guest_order_id,
                'station' => $t->station,
                'label' => MenuCategory::STATION_LABELS[$t->station] ?? $t->station,
                'place' => $t->payload['place'] ?? '',
                'time' => $t->payload['time'] ?? '',
                'dishes' => collect($t->payload['lines'] ?? [])->map(fn ($l) => "{$l['qty']}x {$l['name']}")->implode(', '),
                'waiting' => $t->order?->lines->where('station', $t->station)->count() ?? 0,
            ])->values();
    }

    /**
     * Tickets this device printed just before its printer dropped, printed once more as they were, marked as printed
     * again after a printer drop (the kitchen checks it is not made twice). Only tickets of the device's stations it
     * printed itself in the last AGAIN_MINUTES, and each ticket once.
     *
     * @param  array<int, int>  $ids
     * @return int tickets made
     */
    public function again(Device $device, array $ids): int
    {
        $tickets = KitchenTicket::where('outlet_id', $device->outlet_id)->whereIn('station', $device->print_stations ?? [])
            ->whereIn('id', $ids)->where('printed_by', $device->id)
            ->where('printed_at', '>=', now()->subMinutes(self::AGAIN_MINUTES))->get();
        $done = KitchenTicket::where('outlet_id', $device->outlet_id)->whereIn('payload->again_of', $tickets->pluck('id'))
            ->pluck('payload')->map(fn ($p) => $p['again_of'])->all();
        $made = 0;
        foreach ($tickets->reject(fn (KitchenTicket $t) => in_array($t->id, $done) || isset($t->payload['again_of'])) as $t) {
            KitchenTicket::create([
                'outlet_id' => $t->outlet_id,
                'guest_order_id' => $t->guest_order_id,
                'station' => $t->station,
                'kind' => $t->kind,
                'payload' => [...$t->payload, 'again_of' => $t->id],
            ]);
            $made++;
        }

        return $made;
    }

    /** @param  Collection<int, GuestOrderLine>  $lines */
    private function make(GuestOrder $order, string $kind, Collection $lines, ?string $reason = null, ?string $approved = null): int
    {
        $order->loadMissing('table', 'decidedBy');
        $tz = config('app.display_timezone');
        $made = 0;
        foreach ($lines->groupBy(fn (GuestOrderLine $l) => $l->station ?: 'dapur') as $station => $group) {
            KitchenTicket::create([
                'outlet_id' => $order->outlet_id,
                'guest_order_id' => $order->id,
                'station' => $station,
                'kind' => $kind,
                'payload' => [
                    'place' => $order->place(),
                    'channel' => $order->channel,
                    'guest' => $order->table->takeaway ? null : $order->customer_name,
                    'number' => $order->id,
                    'time' => now()->timezone($tz)->format('H.i'),
                    'waiter' => $order->decidedBy?->name,
                    'reason' => $reason,
                    'approved' => $approved,
                    'lines' => $group->map(fn (GuestOrderLine $l) => [
                        'name' => $l->name,
                        'qty' => $l->qty,
                        'options' => array_values(array_map(fn ($o) => $o['value'], $l->options ?? [])),
                        'note' => $l->note,
                    ])->values()->all(),
                ],
            ]);
            $made++;
        }

        return $made;
    }

    /**
     * Tickets the device prints now: its stations whose printer its page reported connected, oldest first.
     *
     * @param  array<int, string>  $connected
     * @return Collection<int, KitchenTicket>
     */
    public function pending(Device $device, array $connected): Collection
    {
        $stations = array_values(array_intersect($device->print_stations ?? [], $connected));
        if (! $stations) {
            return collect();
        }

        return KitchenTicket::where('outlet_id', $device->outlet_id)->whereIn('station', $stations)->whereNull('printed_at')
            ->where('created_at', '>=', now()->subHours(self::KEEP_HOURS))
            ->orderBy('id')->limit(10)->get();
    }

    /**
     * Tickets of the device's stations whose printer is not connected: they wait, and the printer page sounds for them
     * (once per ticket, and an alarm while they wait).
     *
     * @param  array<int, string>  $connected
     * @return Collection<int, array{station: string, label: string, ids: array<int, int>, seconds: int}>
     */
    public function waiting(Device $device, array $connected): Collection
    {
        $stations = array_values(array_diff($device->print_stations ?? [], $connected));
        if (! $stations) {
            return collect();
        }

        return KitchenTicket::where('outlet_id', $device->outlet_id)->whereIn('station', $stations)->whereNull('printed_at')
            ->where('created_at', '>=', now()->subHours(self::KEEP_HOURS))
            ->orderBy('id')->get(['id', 'station', 'created_at'])
            ->groupBy('station')
            ->map(fn (Collection $tickets, string $station) => [
                'station' => $station,
                'label' => MenuCategory::STATION_LABELS[$station] ?? $station,
                'ids' => $tickets->take(-10)->pluck('id')->values()->all(),
                'seconds' => (int) $tickets->first()->created_at->diffInSeconds(now(), true),
            ])->values();
    }

    /**
     * @param  array<int, int>  $ids
     * @return int tickets marked printed
     */
    public function printed(Device $device, array $ids): int
    {
        return KitchenTicket::where('outlet_id', $device->outlet_id)->whereIn('station', $device->print_stations ?? [])
            ->whereIn('id', $ids)->whereNull('printed_at')
            ->update(['printed_at' => now(), 'printed_by' => $device->id]);
    }

    /**
     * This device prints these stations from now on; another device of the outlet that printed one of them stops.
     *
     * @param  array<int, string>  $stations
     */
    public function assign(Device $device, array $stations): void
    {
        $stations = array_values(array_intersect(MenuCategory::STATIONS, $stations));
        DB::transaction(function () use ($device, $stations) {
            Device::where('outlet_id', $device->outlet_id)->whereKeyNot($device->id)->whereNotNull('print_stations')->lockForUpdate()->get()
                ->each(function (Device $other) use ($stations) {
                    $kept = array_values(array_diff($other->print_stations ?? [], $stations));
                    if ($kept !== $other->print_stations) {
                        $other->forceFill(['print_stations' => $kept ?: null])->save();
                    }
                });
            $device->forceFill(['print_stations' => $stations ?: null])->save();
        });
    }

    /** What the printer page reports on each poll: which of its stations have a connected printer. */
    /**
     * The printer page's answer: when each of the device's stations last had a connected printer (unix time), so a
     * printer that drops for a few seconds and connects again by itself is not reported.
     */
    public function seen(Device $device, array $connected): void
    {
        $before = $device->printer_status ?? [];
        $status = [];
        foreach ($device->print_stations ?? [] as $station) {
            $last = array_is_list($before) ? null : ($before[$station] ?? null);
            $status[$station] = in_array($station, $connected, true) ? now()->timestamp : $last;
        }
        $device->forceFill(['printer_status' => $status, 'printer_seen_at' => now()])->save();
    }

    /**
     * Problems with the outlet's tickets, for the service station: a station nobody prints, a printer page closed or a
     * printer disconnected, tickets waiting too long.
     *
     * @return array<int, string>
     */
    public function problems(Outlet $outlet): array
    {
        if (! $outlet->kitchen_tickets) {
            return [];
        }
        $label = fn (string $s) => MenuCategory::STATION_LABELS[$s] ?? $s;
        $devices = Device::where('outlet_id', $outlet->id)->whereNull('revoked_at')->whereNotNull('print_stations')->get();
        $late = now()->subSeconds(self::LATE_SECONDS);
        $waiting = KitchenTicket::where('outlet_id', $outlet->id)->whereNull('printed_at')
            ->where('created_at', '>=', now()->subHours(self::KEEP_HOURS))
            ->selectRaw('station, count(*) as n, min(created_at) as oldest')->groupBy('station')->get()->keyBy('station');

        $problems = [];
        foreach ($this->stations($outlet) as $station) {
            $device = $devices->first(fn (Device $d) => in_array($station, $d->print_stations, true));
            if (! $device) {
                $problems[] = "Belum ada perangkat yang mencetak tiket {$label($station)}. Buka halaman Printer dapur/bar dan pilih printernya.";
            } elseif (! $device->printer_seen_at || $device->printer_seen_at->lt($late)) {
                $problems[] = "Halaman printer di {$device->name} tidak terbuka atau tanpa sinyal, jadi tiket {$label($station)} tidak tercetak.";
            } else {
                $status = $device->printer_status ?? [];
                $last = array_is_list($status) ? null : ($status[$station] ?? null);
                if ($last === null) {
                    $problems[] = "Printer {$label($station)} belum tersambung di {$device->name}. Pilih printernya di halaman Printer dapur/bar.";
                } elseif ($last < now()->subSeconds(self::DROP_SECONDS)->timestamp) {
                    $since = Carbon::createFromTimestamp($last)->timezone(config('app.display_timezone'))->format('H.i');
                    $problems[] = "Printer {$label($station)} terputus dari {$device->name} sejak {$since}. Nyalakan atau dekatkan printer; bila tetap putus, tekan Sambung lagi.";
                }
            }
            $w = $waiting[$station] ?? null;
            if ($w && Carbon::parse($w->oldest)->lt($late)) {
                $problems[] = "{$w->n} tiket {$label($station)} belum tercetak.";
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Stations the outlet's menu uses, kitchen first.
     *
     * @return array<int, string>
     */
    public function stations(Outlet $outlet): array
    {
        return collect(MenuCategory::STATIONS)
            ->filter(fn ($s) => MenuItem::where('outlet_id', $outlet->id)->where('active', true)
                ->whereHas('category', fn ($q) => $q->where('station', $s))->exists())
            ->values()->all();
    }

    /** Whether every ticket of the order is printed (null: the order has no tickets). */
    public static function printedAll(GuestOrder $order): ?bool
    {
        if (! $order->kitchen_tickets) {
            return null;
        }

        return ! KitchenTicket::where('guest_order_id', $order->id)->whereNull('printed_at')->exists();
    }
}
