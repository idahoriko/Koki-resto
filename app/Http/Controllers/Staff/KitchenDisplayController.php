<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The kitchen and bar screens (POS phase P4): dishes of guest orders the service station confirmed, for one station
 * (the menu category's when ordered), oldest first, until staff mark them out. A wrong tap can be put back for a
 * while. The outlet always comes from the device; who marked a dish out from the PIN session.
 */
class KitchenDisplayController extends Controller
{
    /** How long a dish marked out can still be put back on the screen. */
    public const UNDO_MINUTES = 30;

    public function index(Request $request, string $station): Response
    {
        $device = $request->attributes->get('device');
        $tz = config('app.display_timezone');
        $waiting = fn ($q) => $q->where('station', $station)->whereNull('prepared_at');
        $recent = fn ($q) => $q->where('station', $station)->where('prepared_at', '>=', now()->subMinutes(self::UNDO_MINUTES));

        return Inertia::render('staf/Layar', [
            'outlet' => $device->outlet->name,
            'staff' => $request->attributes->get('staff')->name,
            'station' => $station,
            'undoMinutes' => self::UNDO_MINUTES,
            'tickets' => fn () => GuestOrder::with(['table', 'decidedBy', 'lines' => $waiting])
                ->where('outlet_id', $device->outlet_id)->where('status', GuestOrder::CONFIRMED)
                ->whereHas('lines', $waiting)
                ->orderBy('decided_at')->orderBy('id')->limit(60)->get()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'table' => $o->table->label(),
                    'confirmed_at' => $o->decided_at->toIso8601String(),
                    'time' => $o->decided_at->timezone($tz)->format('H.i'),
                    'confirmed_by' => $o->decidedBy?->name,
                    'lines' => $o->lines->map(fn (GuestOrderLine $l) => [
                        'id' => $l->id,
                        'name' => $l->name,
                        'qty' => $l->qty,
                        'options' => array_map(fn ($opt) => $opt['value'], $l->options),
                        'note' => $l->note,
                    ]),
                ]),
            'done' => fn () => GuestOrder::with(['table', 'lines' => $recent])
                ->where('outlet_id', $device->outlet_id)
                ->whereHas('lines', $recent)
                ->get()
                ->sortByDesc(fn (GuestOrder $o) => $o->lines->max('prepared_at'))
                ->take(30)->values()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'table' => $o->table->label(),
                    'time' => $o->lines->max('prepared_at')->timezone($tz)->format('H.i'),
                    'lines' => $o->lines->map(fn (GuestOrderLine $l) => ['id' => $l->id, 'name' => $l->name, 'qty' => $l->qty]),
                ]),
        ]);
    }

    /** Dishes out of the kitchen or bar: they leave the screen and, later, go on the table's bill. */
    public function out(Request $request, string $station): RedirectResponse
    {
        $lines = $this->lines($request, $station)->whereNull('prepared_at')
            ->whereHas('order', fn ($q) => $q->where('status', GuestOrder::CONFIRMED))->get();
        if ($lines->isEmpty()) {
            return back()->with('notice', 'Menu itu sudah keluar atau bukan untuk layar ini.');
        }

        GuestOrderLine::whereIn('id', $lines->modelKeys())->whereNull('prepared_at')
            ->update(['prepared_at' => now(), 'prepared_by' => $request->attributes->get('staff')->id]);

        return back()->with('notice', self::summary($lines, 'keluar'));
    }

    /** A wrong tap: the dish goes back on the screen, for a while after it was marked out. */
    public function back(Request $request, string $station): RedirectResponse
    {
        $lines = $this->lines($request, $station)->whereNotNull('prepared_at')->get();
        if ($lines->isEmpty()) {
            return back()->with('notice', 'Menu itu belum keluar atau bukan untuk layar ini.');
        }
        $recent = $lines->filter(fn (GuestOrderLine $l) => $l->prepared_at->gte(now()->subMinutes(self::UNDO_MINUTES)));
        if ($recent->isEmpty()) {
            return back()->with('notice', 'Menu itu sudah terlalu lama keluar untuk dikembalikan.');
        }

        GuestOrderLine::whereIn('id', $recent->modelKeys())->update(['prepared_at' => null, 'prepared_by' => null]);

        return back()->with('notice', self::summary($recent, 'kembali ke antrian'));
    }

    /** The lines asked for that belong to this screen: this station, of the device's outlet. */
    private function lines(Request $request, string $station): Builder
    {
        $ids = $request->validate([
            'line_ids' => ['required', 'array', 'min:1', 'max:50'],
            'line_ids.*' => ['integer'],
        ])['line_ids'];
        $outlet = $request->attributes->get('device')->outlet_id;

        return GuestOrderLine::with('order.table')->whereIn('id', $ids)->where('station', $station)
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $outlet));
    }

    /** "Meja 5: 2× Sirloin Wagyu, 1× Teh keluar." per table. */
    private static function summary(Collection $lines, string $what): string
    {
        return $lines->groupBy(fn (GuestOrderLine $l) => $l->order->table->label())
            ->map(fn ($group, $table) => "{$table}: ".$group->map(fn (GuestOrderLine $l) => "{$l->qty}× {$l->name}")->implode(', ')." {$what}.")
            ->implode(' ');
    }
}
