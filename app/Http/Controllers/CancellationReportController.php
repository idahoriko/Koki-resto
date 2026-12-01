<?php

namespace App\Http\Controllers;

use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\Outlet;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Back office report of cancelled guest orders and dishes, per outlet and day (local time), for managers and
 * finance: by stage (the guest, the service station, the kitchen or bar, the cashier with a manager's PIN, deleted
 * straight in the Odoo cashier), with value, reason, who and who approved; plus dishes confirmed long ago that never
 * came out. Odoo's sales already leave cancelled dishes out; this shows what was cancelled and why.
 */
class CancellationReportController extends Controller
{
    /** A confirmed dish neither out nor cancelled after this long shows under "Belum keluar". */
    public const NOT_OUT_MINUTES = 60;

    public function index(Request $request): Response
    {
        Gate::authorize('decide-submissions');
        [$outlets, $outlet, $day] = $this->filters($request);
        $rows = $this->query($outlet, $day)->get();
        $tz = config('app.display_timezone');

        return Inertia::render('pembatalan/Index', [
            'outlets' => $outlets->map->only('id', 'name')->values(),
            'outlet' => $outlet?->id,
            'date' => $day->format('Y-m-d'),
            'stages' => collect(GuestOrderCancellation::STAGES)->map(fn ($label, $stage) => [
                'stage' => $stage,
                'label' => $label,
                'qty' => (int) $rows->where('stage', $stage)->sum('qty'),
                'value' => Money::clean($rows->where('stage', $stage)->sum('value')),
            ])->values(),
            'total' => Money::clean($rows->sum('value')),
            'rows' => $rows->map(fn (GuestOrderCancellation $c) => [
                'id' => $c->id,
                'time' => $c->happened_at->timezone($tz)->format('H.i'),
                'outlet' => $c->outlet?->name,
                'table' => $c->order?->table?->label(),
                'name' => $c->name,
                'qty' => $c->qty,
                'value' => Money::clean($c->value),
                'stage' => $c->stage,
                'stage_label' => GuestOrderCancellation::STAGES[$c->stage] ?? $c->stage,
                'reason' => $c->reason,
                'by' => $c->cancelledBy?->name ?? ($c->stage === 'tamu' ? 'Tamu' : null),
                'approved_by' => $c->approvedBy?->name,
            ]),
            'notOut' => $this->notOut($outlet, $day)->map(fn (GuestOrderLine $l) => [
                'id' => $l->id,
                'outlet' => $l->order->outlet?->name,
                'table' => $l->order->table?->label(),
                'name' => $l->name,
                'qty' => $l->qty,
                'confirmed' => $l->order->decided_at->timezone($tz)->format('H.i'),
                'minutes' => (int) $l->order->decided_at->diffInMinutes(now()),
            ]),
        ]);
    }

    /** The same rows as a CSV file for finance. */
    public function download(Request $request): StreamedResponse
    {
        Gate::authorize('decide-submissions');
        [, $outlet, $day] = $this->filters($request);
        $rows = $this->query($outlet, $day)->get();
        $tz = config('app.display_timezone');

        return response()->streamDownload(function () use ($rows, $tz) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Tanggal', 'Jam', 'Outlet', 'Meja', 'Menu', 'Porsi', 'Nilai', 'Tahap', 'Alasan', 'Dibatalkan oleh', 'Disetujui oleh']);
            foreach ($rows as $c) {
                $at = $c->happened_at->timezone($tz);
                fputcsv($out, [
                    $at->format('Y-m-d'), $at->format('H:i'), $c->outlet?->name, $c->order?->table?->label(), $c->name, $c->qty,
                    Money::clean($c->value), GuestOrderCancellation::STAGES[$c->stage] ?? $c->stage, $c->reason,
                    $c->cancelledBy?->name ?? ($c->stage === 'tamu' ? 'Tamu' : ''), $c->approvedBy?->name,
                ]);
            }
            fclose($out);
        }, "pembatalan-{$day->format('Y-m-d')}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: Collection, 1: ?Outlet, 2: CarbonImmutable} */
    private function filters(Request $request): array
    {
        $outlets = Outlet::orderBy('name')->get(['id', 'name']);
        // An outlet id from the browser counts only when it is one of the tenant's.
        $outlet = $request->filled('outlet') ? $outlets->firstWhere('id', (int) $request->input('outlet')) : null;
        $tz = config('app.display_timezone');
        $date = $request->input('tanggal');
        $day = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $date, $tz)
            : CarbonImmutable::now($tz)->startOfDay();

        return [$outlets, $outlet, $day];
    }

    private function query(?Outlet $outlet, CarbonImmutable $day): Builder
    {
        return GuestOrderCancellation::with(['outlet:id,name', 'order.table', 'cancelledBy:id,name', 'approvedBy:id,name'])
            ->when($outlet, fn ($q) => $q->where('outlet_id', $outlet->id))
            ->where('happened_at', '>=', $day->utc())->where('happened_at', '<', $day->addDay()->utc())
            ->orderBy('happened_at')->orderBy('id');
    }

    /** Dishes confirmed that day, long enough ago, that neither came out nor were cancelled. */
    private function notOut(?Outlet $outlet, CarbonImmutable $day)
    {
        return GuestOrderLine::with(['order.table', 'order.outlet:id,name'])
            ->whereNull('prepared_at')->whereNull('cancelled_at')->where('qty', '>', 0)
            ->whereHas('order', fn ($q) => $q->where('status', GuestOrder::CONFIRMED)
                ->when($outlet, fn ($q) => $q->where('outlet_id', $outlet->id))
                ->where('decided_at', '>=', $day->utc())->where('decided_at', '<', $day->addDay()->utc())
                ->where('decided_at', '<=', now()->subMinutes(self::NOT_OUT_MINUTES)))
            ->get()
            ->sortBy(fn (GuestOrderLine $l) => $l->order->decided_at)->values();
    }
}
