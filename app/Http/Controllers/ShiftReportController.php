<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReportFilters;
use App\Models\Outlet;
use App\Models\OutletShift;
use App\Shifts\ShiftReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Back office "Laporan shift": the shifts opened on a day (local time), per outlet or all, each with its report
 * (App\Shifts\ShiftReport): orders, sales per cashier, cancellations, service minutes, what was left open at closing,
 * ticket printing. Also as a CSV file.
 */
class ShiftReportController extends Controller
{
    use ReportFilters;

    public function index(Request $request, ShiftReport $report): Response
    {
        Gate::authorize('decide-submissions');
        [$outlets, $outlet, $day] = $this->reportFilters($request);

        return Inertia::render('shift/Index', [
            'outlets' => $outlets->map->only('id', 'name')->values(),
            'outlet' => $outlet?->id,
            'date' => $day->format('Y-m-d'),
            'shifts' => $this->shifts($outlet, $day)->map(fn (OutletShift $s) => $report->for($s))->values(),
        ]);
    }

    /** One row per figure of each shift, for finance. */
    public function download(Request $request, ShiftReport $report): StreamedResponse
    {
        Gate::authorize('decide-submissions');
        [, $outlet, $day] = $this->reportFilters($request);
        $reports = $this->shifts($outlet, $day)->map(fn (OutletShift $s) => $report->for($s));

        return response()->streamDownload(function () use ($reports) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Outlet', 'Dibuka', 'Dibuka oleh', 'Ditutup', 'Ditutup oleh', 'Bagian', 'Rincian', 'Jumlah', 'Nilai']);
            foreach ($reports as $r) {
                foreach ($this->rows($r) as $row) {
                    fputcsv($out, [$r['outlet'], $r['opened_at'], $r['opened_by'], $r['closed_at'] ?? 'masih buka', $r['closed_by'], ...$row]);
                }
            }
            fclose($out);
        }, "shift-{$day->format('Y-m-d')}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return Collection<int, OutletShift> shifts opened that day, by outlet then time */
    private function shifts(?Outlet $outlet, CarbonImmutable $day): Collection
    {
        return OutletShift::with(['outlet:id,name', 'openedBy:id,name', 'closedBy:id,name'])
            ->when($outlet, fn ($q) => $q->where('outlet_id', $outlet->id))
            ->where('opened_at', '>=', $day->utc())->where('opened_at', '<', $day->addDay()->utc())
            ->get()->sortBy(fn (OutletShift $s) => [$s->outlet?->name, $s->opened_at->timestamp])->values();
    }

    /** @return array<int, array{0: string, 1: ?string, 2: int|float|string|null, 3: int|float|null}> section, detail, count, value */
    private function rows(array $r): array
    {
        $min = fn ($stats) => $stats['median'] === null ? null : "median {$stats['median']} mnt, terlama {$stats['max']} mnt";
        $rows = [
            ['Pesanan', 'Masuk', $r['orders']['placed'], null],
            ['Pesanan', 'Dikonfirmasi', $r['orders']['confirmed'], null],
            ['Pesanan', 'Ditolak', $r['orders']['rejected'], null],
            ['Pesanan', 'Dibatalkan tamu', $r['orders']['cancelled'], null],
            ['Pesanan', 'Menunggu', $r['orders']['waiting'], null],
        ];
        foreach ($r['sales']['counters'] as $counter) {
            foreach ($counter['groups'] as $group) {
                $rows[] = ["Penjualan {$counter['label']}", $group['label'], $group['portions'], $group['total']];
            }
            $rows[] = ["Penjualan {$counter['label']}", 'Total', $counter['portions'], $counter['total']];
        }
        $rows[] = ['Penjualan', 'Total', $r['sales']['portions'], $r['sales']['total']];
        foreach ($r['cancelled']['stages'] as $stage) {
            $rows[] = ['Pembatalan', $stage['label'], $stage['qty'], $stage['value']];
        }
        $rows[] = ['Waktu layanan', 'Sampai dikonfirmasi', $min($r['times']['decide']), null];
        $rows[] = ['Waktu layanan', 'Sampai keluar', $min($r['times']['out']), null];
        $rows[] = ['Waktu layanan', 'Sampai diantar', $min($r['times']['served']), null];
        foreach ($r['warnings'] as $w) {
            $rows[] = [$r['open'] ? 'Masih terbuka' : 'Terbuka saat tutup', $w['label'].': '.implode('; ', $w['items']), $w['count'], null];
        }
        if ($p = $r['printer']) {
            $rows[] = ['Printer', 'Tiket dibuat', $p['tickets'], null];
            $rows[] = ['Printer', 'Tercetak terlambat', $p['late'], null];
            $rows[] = ['Printer', 'Belum tercetak', $p['unprinted'], null];
            $rows[] = ['Printer', 'Cetak ulang', $p['reprints'], null];
        }
        if ($r['note']) {
            $rows[] = ['Catatan', $r['note'], null, null];
        }

        return $rows;
    }
}
