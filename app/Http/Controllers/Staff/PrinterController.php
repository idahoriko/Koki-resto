<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\ChecksManagerPin;
use App\Models\Device;
use App\Models\GuestOrder;
use App\Models\KitchenTicket;
use App\Models\MenuCategory;
use App\Models\StaffMember;
use App\Ordering\CancelGuestOrder;
use App\Ordering\KitchenTickets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Printer dapur/bar": the page on the phone or tablet next to the kitchen and bar that prints their tickets on
 * Bluetooth receipt printers (App\Ordering\KitchenTickets). The device picks the stations it prints; the browser
 * connects the printers (Web Bluetooth), asks for tickets every few seconds and says which it printed.
 */
class PrinterController extends Controller
{
    use ChecksManagerPin;

    public function index(Request $request, KitchenTickets $tickets): Response
    {
        $device = $request->attributes->get('device');
        $others = Device::where('outlet_id', $device->outlet_id)->whereKeyNot($device->id)->whereNull('revoked_at')->whereNotNull('print_stations')->get();

        return Inertia::render('staf/Printer', [
            'outlet' => $device->outlet->name,
            'staff' => $request->attributes->get('staff')->name,
            'device' => $device->name,
            'back' => $device->isPrinter() ? null : route('staf.home'),
            'ticketsOn' => (bool) $device->outlet->kitchen_tickets,
            'stations' => collect($tickets->stations($device->outlet))->map(fn (string $s) => [
                'key' => $s,
                'label' => MenuCategory::STATION_LABELS[$s],
                'other' => $others->first(fn (Device $d) => in_array($s, $d->print_stations, true))?->name,
            ])->values(),
            'mine' => $device->print_stations ?? [],
            // Loaded when the staff open "Cetak ulang".
            'recent' => Inertia::optional(fn () => $tickets->recent($device)),
            'managers' => StaffMember::where('outlet_id', $device->outlet_id)->where('role', CancelGuestOrder::MANAGER_ROLE)
                ->where('active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** A lost or unreadable ticket printed again from the printer device, approved with the manager's PIN. */
    public function reprint(Request $request, KitchenTickets $tickets): RedirectResponse
    {
        $device = $request->attributes->get('device');
        $data = $request->validate([
            'order_id' => ['required', 'integer'],
            'station' => ['required', 'string', Rule::in($device->print_stations ?? [])],
            'manager_id' => ['required', 'integer'],
            'pin' => ['required', 'string', 'max:12'],
        ]);
        $order = GuestOrder::where('outlet_id', $device->outlet_id)->where('kitchen_tickets', true)
            ->where('status', GuestOrder::CONFIRMED)->findOrFail($data['order_id']);
        $manager = $this->managerByPin($device, (int) $data['manager_id'], $data['pin']);
        $label = MenuCategory::STATION_LABELS[$data['station']];

        return back()->with('notice', $tickets->reprint($order, $manager, $data['station'])
            ? "Tiket {$label} {$order->place()} dicetak ulang, disetujui {$manager->name}."
            : "Semua menu {$label} {$order->place()} sudah diantar atau dibatalkan, tidak ada yang dicetak ulang.");
    }

    /** Tickets that may not have come out of a printer that dropped right after: printed once more (JSON). */
    public function again(Request $request, KitchenTickets $tickets): JsonResponse
    {
        $ids = array_map('intval', $request->validate(['ids' => ['required', 'array', 'max:20'], 'ids.*' => ['integer']])['ids']);

        return response()->json(['made' => $tickets->again($request->attributes->get('device'), $ids)]);
    }

    /** The stations this device prints from now on (taken over from another device of the outlet). */
    public function stations(Request $request, KitchenTickets $tickets): RedirectResponse
    {
        $data = $request->validate([
            'stations' => ['present', 'array', 'max:4'],
            'stations.*' => ['string', Rule::in(MenuCategory::STATIONS)],
        ]);
        $device = $request->attributes->get('device');
        $tickets->assign($device, $data['stations']);
        $labels = collect($device->print_stations ?? [])->map(fn ($s) => MenuCategory::STATION_LABELS[$s])->implode(', ');

        return back()->with('notice', $labels ? "{$device->name} mencetak tiket {$labels}." : "{$device->name} tidak mencetak tiket lagi.");
    }

    /**
     * The page's poll: which stations have a connected printer; the answer is the tickets to print now, and the
     * tickets that wait for a printer not connected (the page sounds for them).
     */
    public function queue(Request $request, KitchenTickets $tickets): JsonResponse
    {
        $connected = $this->connected($request);
        $device = $request->attributes->get('device');
        $tickets->seen($device, $connected);

        return response()->json([
            'on' => (bool) $device->outlet->kitchen_tickets,
            'stations' => $device->print_stations ?? [],
            'tickets' => $tickets->pending($device, $connected)->map(fn (KitchenTicket $t) => [
                'id' => $t->id,
                'station' => $t->station,
                'label' => MenuCategory::STATION_LABELS[$t->station] ?? $t->station,
                'kind' => $t->kind,
                ...$t->payload,
            ])->values(),
            'waiting' => $tickets->waiting($device, $connected),
        ]);
    }

    public function printed(Request $request, KitchenTickets $tickets): JsonResponse
    {
        $ids = array_map('intval', $request->validate(['ids' => ['required', 'array', 'max:20'], 'ids.*' => ['integer']])['ids']);

        return response()->json(['printed' => $tickets->printed($request->attributes->get('device'), $ids)]);
    }

    /** @return array<int, string> */
    private function connected(Request $request): array
    {
        return $request->validate([
            'connected' => ['present', 'array', 'max:4'],
            'connected.*' => ['string', Rule::in(MenuCategory::STATIONS)],
        ])['connected'];
    }
}
