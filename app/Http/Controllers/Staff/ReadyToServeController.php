<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\MenuCategory;
use App\Ordering\ServeDishes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Siap saji screen (the pass between the kitchen and the dining room): dishes out of the kitchen and bar, per table,
 * the longest waiting first, until a waiter takes them to the table and taps "Diantar". Opened on a pass device, from
 * the service station, or from a waiter's phone. Outlet from the device; who served from the PIN session.
 */
class ReadyToServeController extends Controller
{
    public function index(Request $request): Response
    {
        $device = $request->attributes->get('device');
        $tz = config('app.display_timezone');
        $recent = fn ($q) => $q->where('served_at', '>=', now()->subMinutes(ServeDishes::UNDO_MINUTES));

        return Inertia::render('staf/SiapSaji', [
            'outlet' => $device->outlet->name,
            'staff' => $request->attributes->get('staff')->name,
            'title' => 'Siap saji',
            'undoMinutes' => ServeDishes::UNDO_MINUTES,
            'manualBilling' => ! $device->outlet->billsToOdoo(),
            // The service station comes back to its orders; a pass screen stays here.
            'back' => $device->isStation() ? route('staf.orders.index') : ($device->isPass() ? null : route('staf.home')),
            'tickets' => fn () => ServeDishes::waiting($device->outlet)->with('order.table')->get()
                // One card per table; each take away order is its own.
                ->groupBy(fn (GuestOrderLine $l) => $l->order->table->takeaway ? "o{$l->guest_order_id}" : "t{$l->order->dining_table_id}")
                ->map(function ($group, $key) use ($tz) {
                    // Out of the kitchen, or (printed tickets) confirmed and still being made.
                    $since = fn (GuestOrderLine $l) => $l->prepared_at ?? $l->order->decided_at;
                    $group = $group->sortBy(fn (GuestOrderLine $l) => [$since($l)->timestamp, $l->id])->values();
                    $first = $group->first();

                    return [
                        'key' => $key,
                        'table' => $first->order->place(),
                        'guest' => $first->order->table->takeaway ? null
                            : ($group->pluck('order.customer_name')->filter()->unique()->implode(', ') ?: null),
                        'out_at' => $since($first)->toIso8601String(),
                        'time' => $since($first)->timezone($tz)->format('H.i'),
                        // Every dish still being made (printed tickets): the timer counts like the kitchen's.
                        'making' => $group->every(fn (GuestOrderLine $l) => ServeDishes::making($l)),
                        'lines' => $group->map(fn (GuestOrderLine $l) => [
                            'id' => $l->id,
                            'name' => $l->name,
                            'qty' => $l->qty,
                            'options' => array_map(fn ($opt) => $opt['value'], $l->options ?? []),
                            'note' => $l->note,
                            'station' => MenuCategory::STATION_LABELS[$l->station] ?? null,
                            'out_at' => $since($l)->toIso8601String(),
                            'making' => ServeDishes::making($l),
                        ])->all(),
                    ];
                })
                ->sortBy('out_at')->take(60)->values(),
            'done' => fn () => GuestOrder::with(['table', 'lines' => $recent])
                ->where('outlet_id', $device->outlet_id)
                ->whereHas('lines', $recent)
                ->get()
                ->sortByDesc(fn (GuestOrder $o) => $o->lines->max('served_at'))
                ->take(30)->values()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'table' => $o->place(),
                    'time' => $o->lines->max('served_at')->timezone($tz)->format('H.i'),
                    'lines' => $o->lines->map(fn (GuestOrderLine $l) => ['id' => $l->id, 'name' => $l->name, 'qty' => $l->qty]),
                    // On the Odoo bill or entered at the cashier: no longer put back here.
                    'locked' => $o->lines->map(fn (GuestOrderLine $l) => ServeDishes::locked($l))->filter()->first(),
                ]),
        ]);
    }

    /** "Diantar": the dishes are at the table and go to the cashier. */
    public function serve(Request $request, ServeDishes $serve): RedirectResponse
    {
        $lines = $serve->serve($request->attributes->get('device')->outlet, $request->attributes->get('staff'), $this->ids($request));
        if ($lines->isEmpty()) {
            return back()->with('notice', 'Menu itu sudah diantar, belum keluar, atau bukan untuk outlet ini.');
        }

        return back()->with('notice', ServeDishes::summary($lines, 'diantar'));
    }

    /** A wrong tap: the dishes go back on the screen, for a while and until they reach the cashier. */
    public function back(Request $request, ServeDishes $serve): RedirectResponse
    {
        $back = $serve->back($request->attributes->get('device')->outlet, $this->ids($request));

        return back()->with('notice', is_string($back) ? $back : ServeDishes::summary($back, 'kembali ke Siap saji'));
    }

    /** @return array<int, int> */
    private function ids(Request $request): array
    {
        return array_map('intval', $request->validate([
            'line_ids' => ['required', 'array', 'min:1', 'max:50'],
            'line_ids.*' => ['integer'],
        ])['line_ids']);
    }
}
