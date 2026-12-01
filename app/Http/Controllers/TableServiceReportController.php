<?php

namespace App\Http\Controllers;

use App\BackOffice\TableServiceReport;
use App\Http\Controllers\Concerns\ReportFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office "Layanan meja": how fast table orders from the QR were decided, cooked and billed on a day, per outlet
 * (TableServiceReport). Read during the pilot at Obonk Solo and to decide whether to go on.
 */
class TableServiceReportController extends Controller
{
    use ReportFilters;

    public function index(Request $request, TableServiceReport $report): Response
    {
        Gate::authorize('decide-submissions');
        [$outlets, $outlet, $day] = $this->reportFilters($request);

        return Inertia::render('layanan/Index', [
            'outlets' => $outlets->map->only('id', 'name')->values(),
            'outlet' => $outlet?->id,
            'date' => $day->format('Y-m-d'),
            'slowDecide' => TableServiceReport::SLOW_DECIDE_MINUTES,
            'late' => TableServiceReport::LATE_MINUTES,
            'report' => $report->for($outlet, $day),
        ]);
    }
}
