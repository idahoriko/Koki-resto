<?php

namespace App\Http\Controllers;

use App\BackOffice\FinanceReport;
use App\Models\Outlet;
use App\Odoo\OdooException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Back office "Keuangan" (stage L1 of the financial reports, plan document section "Laporan keuangan"): a month's
 * trial balance per branch and PB1 per outlet, read from posted Odoo journal items (App\BackOffice\FinanceReport).
 * ?bulan=YYYY-MM (this month by default), ?cabang=<outlet id>|pusat (all branches by default), ?segar=1 reads Odoo
 * again. Also as CSV: ?jenis=neraca (one row per branch and account) or pb1.
 */
class FinanceReportController extends Controller
{
    public function index(Request $request, FinanceReport $report): Response
    {
        Gate::authorize('decide-submissions');
        [$outlets, $outlet, $headOffice, $month] = $this->filters($request);

        $props = [
            'month' => $month->format('Y-m'),
            'cabang' => $outlet ? (string) $outlet->id : ($headOffice ? FinanceReport::HEAD_OFFICE : null),
            'sections' => FinanceReport::SECTIONS,
            'scopes' => [['value' => '', 'label' => 'Semua cabang']],
            'trial' => null,
            'pb1' => null,
            'warnings' => [],
            'period' => null,
            'error' => null,
        ];
        try {
            $data = $report->read($outlets, $month, $request->boolean('segar'));
        } catch (OdooException $e) {
            Log::warning('Keuangan: Odoo tidak terbaca', ['error' => $e->getMessage()]);

            return Inertia::render('keuangan/Index', [...$props, 'error' => $e->getMessage()]);
        }

        $companies = $report->companiesOf($data, $outlet, $headOffice);

        return Inertia::render('keuangan/Index', [
            ...$props,
            'scopes' => $report->scopes($data, $outlets),
            'trial' => $report->trialBalance($data, $companies),
            'pb1' => $report->pb1($data, $outlets, $companies),
            'warnings' => $report->warnings($data, $outlets, $month),
            'period' => ['from' => $data['from'], 'to' => $data['to'], 'fiscal_year_start' => $data['fiscal_year_start'], 'read_at' => $data['read_at']],
        ]);
    }

    public function download(Request $request, FinanceReport $report): StreamedResponse
    {
        Gate::authorize('decide-submissions');
        [$outlets, $outlet, $headOffice, $month] = $this->filters($request);
        try {
            $data = $report->read($outlets, $month);
        } catch (OdooException $e) {
            abort(503, 'Jurnal Odoo tidak terbaca: '.$e->getMessage());
        }
        $companies = $report->companiesOf($data, $outlet, $headOffice);
        $pb1 = $request->input('jenis') === 'pb1';
        $money = fn (float $v) => round($v) == $v ? (int) $v : $v;

        return response()->streamDownload(function () use ($report, $data, $outlets, $companies, $pb1, $money) {
            $out = fopen('php://output', 'w');
            if ($pb1) {
                fputcsv($out, ['Outlet', 'Saldo awal', 'Penjualan kena PB1', 'PB1 dipungut', 'Disetor atau koreksi', 'Saldo akhir']);
                foreach ($report->pb1($data, $outlets, $companies)['rows'] as $r) {
                    fputcsv($out, [$r['label'], ...array_map($money, [$r['opening'], $r['base'], $r['collected'], $r['paid'], $r['closing']])]);
                }
            } else {
                fputcsv($out, ['Cabang', 'Kelompok', 'Kode', 'Akun', 'Saldo awal', 'Debit', 'Kredit', 'Saldo akhir']);
                // One trial balance per branch (an outlet's companies together), so a file sums back to each branch.
                foreach ($report->groupsByLabel($data, $outlets, $companies) as $label => $ids) {
                    foreach ($report->trialBalance($data, $ids)['sections'] as $section) {
                        foreach ($section['rows'] as $r) {
                            fputcsv($out, [$label, $section['label'], $r['code'], $r['name'],
                                ...array_map($money, [$r['opening'], $r['debit'], $r['credit'], $r['closing']])]);
                        }
                    }
                }
            }
            fclose($out);
        }, ($pb1 ? 'pb1-' : 'neraca-saldo-').$month->format('Y-m').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: Collection<int, Outlet>, 1: ?Outlet, 2: bool, 3: CarbonImmutable} */
    private function filters(Request $request): array
    {
        $outlets = Outlet::orderBy('name')->get(['id', 'name', 'odoo_company_id', 'odoo_pos_company_id']);
        $cabang = (string) $request->input('cabang', '');
        // An outlet id from the browser counts only when it is one of the tenant's.
        $outlet = ctype_digit($cabang) ? $outlets->firstWhere('id', (int) $cabang) : null;
        $tz = config('app.display_timezone');
        $bulan = $request->input('bulan');
        $month = is_string($bulan) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $bulan)
            ? CarbonImmutable::createFromFormat('!Y-m', $bulan, $tz)
            : CarbonImmutable::now($tz)->startOfMonth();

        return [$outlets, $outlet, $cabang === FinanceReport::HEAD_OFFICE, $month];
    }
}
