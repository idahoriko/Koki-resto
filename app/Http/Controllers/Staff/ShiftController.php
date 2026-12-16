<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\ManagesOutlet;
use App\Models\OutletShift;
use App\Shifts\OutletShifts;
use App\Shifts\ShiftReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The outlet's shift on a staff screen, for its manager (staff role lead): open it when the outlet opens, close it at
 * the end of the day after seeing what is still open, then read the shift's summary to check before going home.
 * Other staff only see whether a shift is open (home screen, service station).
 */
class ShiftController extends Controller
{
    use ManagesOutlet;

    public function index(Request $request, OutletShifts $shifts, ShiftReport $report): Response
    {
        $staff = $this->manager($request);
        $outlet = $this->outlet($request);
        $current = $shifts->current($outlet);

        return Inertia::render('staf/Shift', [
            'outlet' => $outlet->name,
            'staff' => $staff->name,
            'shift' => $shifts->status($outlet),
            // What closing now would leave open, and the shift so far.
            'openItems' => $current ? $shifts->openItems($outlet) : [],
            'report' => $current ? $report->for($current) : null,
            'past' => OutletShift::with(['openedBy:id,name', 'closedBy:id,name'])->where('outlet_id', $outlet->id)
                ->whereNotNull('closed_at')->latest('opened_at')->limit(7)->get()
                ->map(fn (OutletShift $s) => [
                    'id' => $s->id,
                    'opened' => OutletShifts::when($s->opened_at),
                    'closed' => OutletShifts::when($s->closed_at),
                    'by' => $s->closedBy?->name,
                    'warnings' => count($s->close_warnings ?? []),
                ]),
        ]);
    }

    public function open(Request $request, OutletShifts $shifts): RedirectResponse
    {
        $staff = $this->manager($request);
        $shift = $shifts->open($this->outlet($request), $staff);

        return redirect()->route('staf.home')->with('notice', 'Shift dibuka '.OutletShifts::when($shift->opened_at)." oleh {$staff->name}.");
    }

    public function close(Request $request, OutletShifts $shifts): RedirectResponse
    {
        $staff = $this->manager($request);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']]);
        $shift = $shifts->close($this->outlet($request), $staff, $data['note'] ?? null);

        return redirect()->route('staf.shift.show', $shift->id)->with('notice', 'Shift ditutup. Cocokkan ringkasan ini sebelum pulang.');
    }

    public function show(Request $request, int $shift, ShiftReport $report): Response
    {
        $staff = $this->manager($request);
        $outlet = $this->outlet($request);
        // Only the device's outlet's shifts (and the tenant's, by the tenant scope).
        $shift = OutletShift::where('outlet_id', $outlet->id)->findOrFail($shift);

        return Inertia::render('staf/ShiftSummary', [
            'outlet' => $outlet->name,
            'staff' => $staff->name,
            'report' => $report->for($shift),
        ]);
    }
}
