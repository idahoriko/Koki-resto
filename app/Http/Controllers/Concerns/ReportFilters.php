<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Outlet;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Outlet and day of a back office report, from ?outlet=<id>&tanggal=YYYY-MM-DD (local time, today by default). */
trait ReportFilters
{
    /** @return array{0: Collection, 1: ?Outlet, 2: CarbonImmutable} the tenant's outlets, the chosen one, the day's start */
    protected function reportFilters(Request $request): array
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
}
