<?php

namespace App\BackOffice;

use App\Models\AccountMapping;
use App\Models\GuestOrderCancellation;
use App\Models\Outlet;
use App\Models\Submission;
use App\Odoo\Readers\Ledger;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Back office management profit and loss (finance stage L2): the month's posted Odoo journal items on income and
 * expense accounts, laid out as a restaurant reads them: sales → cost of sales (ingredients, waste, stock count
 * differences) → gross profit → labour → outlet operating costs → operating profit (for an outlet: before head office
 * costs, which stay with the head office company) → items outside operations → net profit. With % of net sales, and
 * last month beside it for one outlet, or every outlet side by side.
 *
 * Each account goes to a line: the one back office chose (AccountMapping), else by its code in Odoo's Indonesian
 * chart (DEFAULT_CODES, longest prefix), else by its Odoo account type. The app books nothing: the figures add up to
 * the same journal items as the trial balance (App\BackOffice\FinanceReport).
 *
 * Amounts are shown as a restaurant reads them: sales positive, costs positive; a negative cost is income or a
 * correction that lowers it.
 */
class ProfitAndLoss
{
    public const GROUPS = [
        'penjualan' => ['label' => 'Penjualan', 'total' => 'Penjualan bersih'],
        'hpp' => ['label' => 'Harga pokok (HPP)', 'total' => 'Jumlah HPP'],
        'tenaga_kerja' => ['label' => 'Tenaga kerja', 'total' => 'Jumlah tenaga kerja'],
        'operasional' => ['label' => 'Biaya operasional outlet', 'total' => 'Jumlah biaya operasional'],
        'lain' => ['label' => 'Di luar operasional', 'total' => 'Jumlah di luar operasional'],
    ];

    /** The restaurant lines, in report order: key => [label, group]. */
    public const LINES = [
        'penjualan' => ['Penjualan', 'penjualan'],
        'penjualan_makanan' => ['Penjualan makanan', 'penjualan'],
        'penjualan_minuman' => ['Penjualan minuman', 'penjualan'],
        'potongan' => ['Diskon dan retur', 'penjualan'],
        'hpp' => ['HPP bahan', 'hpp'],
        'hpp_minuman' => ['HPP minuman', 'hpp'],
        'waste' => ['Waste bahan', 'hpp'],
        'selisih_stok' => ['Selisih hitung stok', 'hpp'],
        'gaji' => ['Gaji, lembur, dan bonus', 'tenaga_kerja'],
        'tunjangan' => ['BPJS, tunjangan, dan biaya karyawan lain', 'tenaga_kerja'],
        'sewa' => ['Sewa tempat', 'operasional'],
        'utilitas' => ['Listrik, air, gas, telepon, internet', 'operasional'],
        'perlengkapan' => ['Perlengkapan dan bahan habis pakai', 'operasional'],
        'perbaikan' => ['Perbaikan dan pemeliharaan', 'operasional'],
        'pemasaran' => ['Pemasaran', 'operasional'],
        'biaya_bayar' => ['Biaya bank, MDR, dan komisi ojol', 'operasional'],
        'selisih_kas' => ['Selisih kas', 'operasional'],
        'operasional_lain' => ['Biaya operasional lain', 'operasional'],
        'penyusutan' => ['Penyusutan dan amortisasi', 'lain'],
        'pajak' => ['Pajak (PPh badan, PPh final, PBB, kendaraan)', 'lain'],
        'lain_lain' => ['Pendapatan dan beban lain-lain', 'lain'],
    ];

    /** Odoo's Indonesian chart of accounts (l10n_id, as installed 17 Des 2026): code or code prefix => line. */
    public const DEFAULT_CODES = [
        '41' => 'penjualan',
        '42' => 'potongan',
        '51' => 'hpp',
        '51000020' => 'waste',
        '51000030' => 'selisih_stok',
        '66110100' => 'hpp', '66110130' => 'hpp', '66110190' => 'hpp',
        '61100010' => 'gaji', '61100020' => 'gaji', '61100030' => 'gaji', '61100040' => 'gaji',
        '61100050' => 'tunjangan', '61100060' => 'tunjangan', '61100100' => 'tunjangan',
        '66110270' => 'tunjangan', '66110300' => 'tunjangan', '66110310' => 'tunjangan',
        '61100110' => 'pajak', '61100120' => 'pajak', '65110070' => 'pajak', '65110071' => 'pajak', '65110072' => 'pajak', '66110320' => 'pajak',
        '63110010' => 'utilitas', '63110020' => 'utilitas',
        '63110040' => 'perlengkapan', '63110041' => 'perlengkapan', '66110000' => 'perlengkapan', '66110120' => 'perlengkapan',
        '65110040' => 'sewa', '65110041' => 'sewa', '65110042' => 'sewa',
        '651101' => 'perbaikan',
        '66110250' => 'pemasaran', '66110260' => 'pemasaran',
        '65110020' => 'biaya_bayar', '66110340' => 'biaya_bayar',
        '99900001' => 'selisih_kas', '99900002' => 'selisih_kas',
        '67' => 'penyusutan',
        '8' => 'lain_lain',
        '91' => 'lain_lain', '99900003' => 'lain_lain', '99900004' => 'lain_lain',
    ];

    /** The line of an account with no code rule, by Odoo account type. */
    public const TYPE_DEFAULTS = [
        'income' => 'penjualan',
        'income_other' => 'lain_lain',
        'expense_direct_cost' => 'hpp',
        'expense' => 'operasional_lain',
        'expense_depreciation' => 'penyusutan',
    ];

    public const TYPE_LABELS = [
        'income' => 'Pendapatan',
        'income_other' => 'Pendapatan lain',
        'expense_direct_cost' => 'Harga pokok',
        'expense' => 'Beban',
        'expense_depreciation' => 'Penyusutan',
    ];

    /** Cancellations after the dish reached the kitchen: food that may have been cooked. */
    private const AFTER_KITCHEN = ['dapur', 'kasir', 'kasir_odoo'];

    /** Stock count statuses that count as approved (held ones may still change; rejected ones never happened). */
    private const APPROVED = [SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Sent, SubmissionStatus::Failed];

    public function __construct(private FinanceReport $report) {}

    /** The automatic line of an account: by code, longest prefix first, else by type. */
    public static function automaticLine(?string $code, string $type): string
    {
        $best = null;
        foreach (self::DEFAULT_CODES as $prefix => $line) {
            $prefix = (string) $prefix;
            if ($code !== null && str_starts_with($code, $prefix) && strlen($prefix) > strlen((string) $best)) {
                $best = $prefix;
            }
        }

        return $best !== null ? self::DEFAULT_CODES[$best] : (self::TYPE_DEFAULTS[$type] ?? 'operasional_lain');
    }

    /** @return array<int, string> Odoo account id => line, as back office set them (lines no longer known are left out) */
    public function mappings(): array
    {
        return AccountMapping::pluck('line', 'odoo_account_id')->filter(fn ($line) => isset(self::LINES[$line]))->all();
    }

    /**
     * The statement for the page: one outlet or the head office against last month, or every outlet side by side
     * with the head office and the sum; plus the app's own figures per outlet.
     */
    public function build(Collection $outlets, ?Outlet $outlet, bool $headOffice, CarbonImmutable $month, array $data): array
    {
        $mappings = $this->mappings();
        if ($outlet || $headOffice) {
            $previous = $this->report->read($outlets, $month->subMonthNoOverflow());
            $columns = [
                ['key' => $month->format('Y-m'), 'label' => $this->monthLabel($month),
                    'amounts' => $this->amounts($data, $this->report->companiesOf($data, $outlet, $headOffice), $mappings)],
                ['key' => $month->subMonthNoOverflow()->format('Y-m'), 'label' => $this->monthLabel($month->subMonthNoOverflow()),
                    'amounts' => $this->amounts($previous, $this->report->companiesOf($previous, $outlet, $headOffice), $mappings)],
            ];
            $current = 0;
        } else {
            $columns = [];
            $heads = collect($data['companies'])->where('head', true)->keys()->all();
            foreach ($outlets as $o) {
                if ($companies = $this->report->companiesOfOutlet($o)) {
                    $columns[] = ['key' => "outlet-{$o->id}", 'label' => $o->name, 'amounts' => $this->amounts($data, $companies, $mappings)];
                }
            }
            if ($heads) {
                $columns[] = ['key' => 'pusat', 'label' => $this->report->companyLabel($data, $outlets, $heads[0]), 'amounts' => $this->amounts($data, $heads, $mappings)];
            }
            $columns[] = ['key' => 'jumlah', 'label' => 'Jumlah', 'amounts' => $this->amounts($data, array_keys($data['companies']), $mappings)];
            $current = count($columns) - 1;
        }

        $statement = $this->statement(array_column($columns, 'amounts'));
        $chosen = $outlet ? collect([$outlet]) : ($headOffice ? collect() : $outlets->filter(fn (Outlet $o) => $this->report->companiesOfOutlet($o)));

        return [
            'columns' => array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label']], $columns),
            'compare' => (bool) ($outlet || $headOffice),
            'rows' => $statement,
            'kpis' => $this->kpis($statement, $current),
            'operations' => $this->operations($chosen->values(), $data, $mappings, $month),
        ];
    }

    /**
     * The month's amount per line for the companies, signed as the report reads it: sales lines credit positive,
     * every other line debit positive.
     *
     * @return array<string, float>
     */
    public function amounts(array $data, array $companies, array $mappings): array
    {
        $amounts = [];
        foreach ($data['moves'] as $move) {
            $account = $data['accounts'][$move['account']] ?? null;
            if (! in_array($move['company'], $companies, true) || ! $account || ! in_array($account['type'], Ledger::PROFIT_AND_LOSS, true)) {
                continue;
            }
            $line = $mappings[$move['account']] ?? self::automaticLine($account['code'], $account['type']);
            $sign = self::LINES[$line][1] === 'penjualan' ? -1 : 1;
            $amounts[$line] = ($amounts[$line] ?? 0) + $sign * $move['balance'];
        }

        return $amounts;
    }

    /**
     * Rows of the statement: lines with a figure in any column, each group's total, and the profit rows.
     *
     * @param  list<array<string, float>>  $columns  amounts per line, one per column
     * @return list<array{key: string, label: string, kind: string, group: ?string, values: list<int|float>, pcts: list<?float>}>
     */
    public function statement(array $columns): array
    {
        $total = fn (string $group) => array_map(fn ($amounts) => array_sum(array_intersect_key($amounts, array_filter(
            self::LINES, fn ($l) => $l[1] === $group))), $columns);
        $totals = array_combine(array_keys(self::GROUPS), array_map($total, array_keys(self::GROUPS)));
        $sales = $totals['penjualan'];
        $row = fn (string $key, string $label, string $kind, ?string $group, array $values) => [
            'key' => $key, 'label' => $label, 'kind' => $kind, 'group' => $group,
            'values' => array_map(fn ($v) => Money::clean($v), $values),
            'pcts' => array_map(fn ($v, $s) => $s > 0 ? round($v / $s * 100, 1) : null, $values, $sales),
        ];
        $minus = fn (array $a, array ...$b) => array_map(fn ($i) => $a[$i] - array_sum(array_map(fn ($x) => $x[$i], $b)), array_keys($a));

        $grossProfit = $minus($sales, $totals['hpp']);
        $operatingProfit = $minus($grossProfit, $totals['tenaga_kerja'], $totals['operasional']);
        $profits = [
            'hpp' => ['laba_kotor', 'Laba kotor', $grossProfit],
            'operasional' => ['laba_operasional', 'Laba operasional', $operatingProfit],
            'lain' => ['laba_bersih', 'Laba bersih', $minus($operatingProfit, $totals['lain'])],
        ];

        $rows = [];
        foreach (self::GROUPS as $group => $labels) {
            $rows[] = ['key' => "kelompok_{$group}", 'label' => $labels['label'], 'kind' => 'group', 'group' => $group, 'values' => [], 'pcts' => []];
            foreach (self::LINES as $key => [$label, $lineGroup]) {
                $values = array_map(fn ($amounts) => $amounts[$key] ?? 0.0, $columns);
                if ($lineGroup === $group && array_filter($values, fn ($v) => round($v, 2) != 0)) {
                    $rows[] = $row($key, $label, 'line', $group, $values);
                }
            }
            $rows[] = $row("total_{$group}", $labels['total'], 'total', $group, $totals[$group]);
            if (isset($profits[$group])) {
                $rows[] = $row($profits[$group][0], $profits[$group][1], 'profit', null, $profits[$group][2]);
            }
        }

        return $rows;
    }

    /** @return list<array{key: string, label: string, value: int|float, pct: ?float}> the restaurant's key ratios for one column */
    private function kpis(array $rows, int $column): array
    {
        $rows = collect($rows)->keyBy('key');
        $value = fn (string $key) => $rows[$key]['values'][$column] ?? 0;
        $sales = $value('total_penjualan');
        $pct = fn ($v) => $sales > 0 ? round($v / $sales * 100, 1) : null;
        $prime = $value('total_hpp') + $value('total_tenaga_kerja');

        return [
            ['key' => 'penjualan', 'label' => 'Penjualan bersih', 'value' => $sales, 'pct' => null],
            ['key' => 'hpp', 'label' => 'HPP (food cost)', 'value' => $value('total_hpp'), 'pct' => $pct($value('total_hpp'))],
            ['key' => 'tenaga_kerja', 'label' => 'Tenaga kerja', 'value' => $value('total_tenaga_kerja'), 'pct' => $pct($value('total_tenaga_kerja'))],
            ['key' => 'prime', 'label' => 'Prime cost (HPP + tenaga kerja)', 'value' => Money::clean($prime), 'pct' => $pct($prime)],
            ['key' => 'laba_operasional', 'label' => 'Laba operasional', 'value' => $value('laba_operasional'), 'pct' => $pct($value('laba_operasional'))],
        ];
    }

    /**
     * What the app recorded in the month per outlet beside what the ledger holds: waste (not rejected, by when staff
     * recorded it), approved stock count differences (a shortfall positive, like a cost), and cancellations. Odoo
     * books waste and count differences only for outlets on perpetual valuation.
     *
     * @return list<array{outlet: string, waste_app: int|float, waste_odoo: int|float, count_app: int|float, count_odoo: int|float, cancelled: int|float, cancelled_after_kitchen: int|float}>
     */
    private function operations(Collection $outlets, array $data, array $mappings, CarbonImmutable $month): array
    {
        if ($outlets->isEmpty()) {
            return [];
        }
        $ids = $outlets->pluck('id');
        $from = $month->startOfMonth()->utc();
        $to = $month->addMonthNoOverflow()->startOfMonth()->utc();
        $inputs = Submission::whereIn('outlet_id', $ids)->whereIn('type', [SubmissionType::Waste, SubmissionType::StockCount])
            ->where('recorded_at', '>=', $from)->where('recorded_at', '<', $to)
            ->get(['outlet_id', 'type', 'status', 'payload']);
        $cancelled = GuestOrderCancellation::whereIn('outlet_id', $ids)->where('happened_at', '>=', $from)->where('happened_at', '<', $to)
            ->get(['outlet_id', 'stage', 'value']);
        $clean = fn ($v) => Money::clean($v);

        return $outlets->sortBy('name')->map(function (Outlet $o) use ($inputs, $cancelled, $data, $mappings, $clean) {
            $mine = $inputs->where('outlet_id', $o->id);
            $ledger = $this->amounts($data, $this->report->companiesOfOutlet($o), $mappings);
            $cancels = $cancelled->where('outlet_id', $o->id);

            return [
                'outlet' => $o->name,
                'waste_app' => $clean($mine->where('type', SubmissionType::Waste)->where('status', '!=', SubmissionStatus::Rejected)
                    ->sum(fn ($s) => $s->payload['estimated_value'] ?? 0)),
                'waste_odoo' => $clean($ledger['waste'] ?? 0),
                'count_app' => $clean(-$mine->where('type', SubmissionType::StockCount)->filter(fn ($s) => in_array($s->status, self::APPROVED, true))
                    ->sum(fn ($s) => $s->payload['total_value_difference'] ?? 0)),
                'count_odoo' => $clean($ledger['selisih_stok'] ?? 0),
                'cancelled' => $clean($cancels->sum('value')),
                'cancelled_after_kitchen' => $clean($cancels->whereIn('stage', self::AFTER_KITCHEN)->sum('value')),
            ];
        })->values()->all();
    }

    private function monthLabel(CarbonImmutable $month): string
    {
        return $month->locale('id')->translatedFormat('F Y');
    }
}
