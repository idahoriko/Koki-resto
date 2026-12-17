<?php

namespace App\BackOffice;

use App\Models\Outlet;
use App\Odoo\Readers\Ledger;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Back office "Keuangan" (stage L1 of the financial reports): a month's trial balance per branch, all branches together,
 * or the head office alone, and PB1 per outlet, from posted Odoo journal items (App\Odoo\Readers\Ledger). The app
 * books nothing: Odoo is the only ledger, and these figures must match Odoo's Journal Items.
 *
 * Amounts are signed like Odoo's balance: debit positive, credit negative.
 */
class FinanceReport
{
    /** Odoo is read once per tenant and month for this long, so switching branch, tab, or CSV does not read it again. */
    public const CACHE_MINUTES = 5;

    public const SECTIONS = [
        'aset' => 'Aset',
        'kewajiban' => 'Kewajiban',
        'ekuitas' => 'Ekuitas',
        'pendapatan' => 'Pendapatan',
        'hpp' => 'HPP dan biaya langsung',
        'beban' => 'Beban',
        'lain' => 'Lain-lain',
    ];

    public const HEAD_OFFICE = 'pusat';

    public function __construct(private Ledger $ledger, private CurrentTenant $tenant) {}

    /** The month as read from Odoo for the tenant's outlets; $fresh reads Odoo again. */
    public function read(Collection $outlets, CarbonImmutable $month, bool $fresh = false): array
    {
        $companies = $this->outletCompanies($outlets);

        return $this->cached($month->format('Y-m'), $companies, $fresh, fn () => $this->ledger->month($companies, $month));
    }

    /** @return list<array{id: int, code: string, name: string, type: string, active: bool}> the income and expense accounts */
    public function accounts(Collection $outlets, bool $fresh = false): array
    {
        $companies = $this->outletCompanies($outlets);

        return $this->cached('akun', $companies, $fresh, fn () => $this->ledger->profitAndLossAccounts($companies));
    }

    /** @return list<int> */
    private function outletCompanies(Collection $outlets): array
    {
        return $outlets->flatMap(fn (Outlet $o) => $this->companiesOfOutlet($o))->unique()->sort()->values()->all();
    }

    private function cached(string $what, array $companies, bool $fresh, callable $read): array
    {
        $key = 'keuangan:'.$this->tenant->id().':'.$what.':'.implode(',', $companies);
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), $read);
    }

    /** @return list<array{value: string, label: string}> the branch choices: all, each outlet, the head office */
    public function scopes(array $data, Collection $outlets): array
    {
        $heads = collect($data['companies'])->where('head', true);

        return [
            ['value' => '', 'label' => 'Semua cabang'],
            ...$outlets->filter(fn (Outlet $o) => $this->companiesOfOutlet($o))->map(fn (Outlet $o) => ['value' => (string) $o->id, 'label' => $o->name])->values(),
            ...($heads->isNotEmpty() ? [['value' => self::HEAD_OFFICE, 'label' => $this->headLabel($heads)]] : []),
        ];
    }

    /** @return list<int> the Odoo companies of a scope: null all, an outlet, or the head office */
    public function companiesOf(array $data, ?Outlet $outlet, bool $headOffice = false): array
    {
        return match (true) {
            $outlet !== null => $this->companiesOfOutlet($outlet),
            $headOffice => collect($data['companies'])->where('head', true)->keys()->all(),
            default => array_keys($data['companies']),
        };
    }

    /**
     * The trial balance of the companies: per account, the balance at the start of the month, the month's debit and
     * credit, and the balance at its end, in sections by account type. Income and expenses count from the start of the
     * fiscal year; what they held before goes to one equity line until finance closes the year.
     */
    public function trialBalance(array $data, array $companies): array
    {
        $rows = [];
        $add = function (int $account, string $field, float $amount) use (&$rows) {
            $rows[$account] ??= ['opening' => 0.0, 'debit' => 0.0, 'credit' => 0.0];
            $rows[$account][$field] += $amount;
        };
        $mine = fn (array $r) => in_array($r['company'], $companies, true) && $r['account'] !== null;
        $profitAndLoss = fn (int $account) => in_array($data['accounts'][$account]['type'] ?? '', Ledger::PROFIT_AND_LOSS, true);

        foreach (array_filter($data['before'], $mine) as $r) {
            $add($r['account'], 'opening', $r['balance']);
        }
        $earlierYears = 0.0;
        foreach (array_filter($data['before_year'], $mine) as $r) {
            if ($profitAndLoss($r['account'])) {
                $add($r['account'], 'opening', -$r['balance']);
                $earlierYears += $r['balance'];
            }
        }
        foreach (array_filter($data['moves'], $mine) as $r) {
            $add($r['account'], 'debit', $r['debit']);
            $add($r['account'], 'credit', $r['credit']);
        }

        $sections = [];
        foreach ($rows as $account => $r) {
            $row = $this->row($data['accounts'][$account]['code'] ?? null, $data['accounts'][$account]['name'] ?? "Akun Odoo #{$account}", $r['opening'], $r['debit'], $r['credit']);
            if ($row['opening'] != 0 || $row['debit'] != 0 || $row['credit'] != 0) {
                $sections[$this->section($data['accounts'][$account]['type'] ?? '')][] = $row;
            }
        }
        if (round($earlierYears, 2) != 0) {
            $sections['ekuitas'][] = $this->row(null, 'Laba rugi tahun-tahun sebelumnya (belum ditutup)', $earlierYears, 0, 0);
        }

        $out = [];
        foreach (self::SECTIONS as $key => $label) {
            if (! empty($sections[$key])) {
                $list = collect($sections[$key])->sortBy(fn ($r) => $r['code'] ?? '~')->values()->all();
                $out[] = ['key' => $key, 'label' => $label, 'rows' => $list, 'totals' => $this->totals($list)];
            }
        }
        $totals = $this->totals(collect($out)->pluck('rows')->flatten(1)->all());

        return [
            'sections' => $out,
            'totals' => $totals,
            'balanced' => abs($totals['debit'] - $totals['credit']) < 0.5 && abs($totals['opening']) < 0.5 && abs($totals['closing']) < 0.5,
        ];
    }

    /**
     * PB1 per outlet (and the head office, if it has any): owed at the start of the month, the sales it was charged on,
     * collected, paid or corrected (other entries on the PB1 payable account), and owed at the end. Owed amounts come
     * from the payable account set on the PB1 tax; without one, only what was collected is known.
     */
    public function pb1(array $data, Collection $outlets, array $companies): array
    {
        $payable = $data['pb1']['accounts'];
        $sum = fn (array $list, string $field, callable $where) => array_sum(array_column(array_filter($list, $where), $field));

        $rows = [];
        foreach ($this->groupsByLabel($data, $outlets, $companies) as $label => $ids) {
            $in = fn (array $r) => in_array($r['company'], $ids, true);
            $onPayable = fn (array $r) => $in($r) && in_array($r['account'], $payable, true);
            $taxOnPayable = $sum($data['pb1']['lines'], 'balance', $onPayable);
            $movement = $sum($data['moves'], 'balance', $onPayable);
            $row = [
                'label' => $label,
                'opening' => $this->money(-$sum($data['before'], 'balance', $onPayable)),
                'base' => $this->money(-$sum($data['pb1']['lines'], 'base', $in)),
                'collected' => $this->money(-$sum($data['pb1']['lines'], 'balance', $in)),
                'paid' => $this->money($movement - $taxOnPayable),
                'closing' => $this->money(-$sum($data['before'], 'balance', $onPayable) - $movement),
            ];
            if (array_filter(array_slice($row, 1), fn ($v) => $v != 0)) {
                $rows[] = $row;
            }
        }
        usort($rows, fn ($a, $b) => strcmp($a['label'], $b['label']));

        $totals = [];
        foreach (['opening', 'base', 'collected', 'paid', 'closing'] as $field) {
            $totals[$field] = $this->money(array_sum(array_column($rows, $field)));
        }

        return [
            'taxes' => $data['pb1']['taxes'],
            'accounts' => array_map(fn ($id) => trim(($data['accounts'][$id]['code'] ?? '').' '.($data['accounts'][$id]['name'] ?? "Akun Odoo #{$id}")), $payable),
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /** @return list<array{key: string, label: string, items: list<string>}> why the month's figures may still change */
    public function warnings(array $data, Collection $outlets, CarbonImmutable $month): array
    {
        $label = fn (?int $company) => $this->companyLabel($data, $outlets, $company);
        $warnings = [];
        if ($month->format('Y-m') === now(config('app.display_timezone'))->format('Y-m')) {
            $warnings[] = ['key' => 'current', 'label' => 'Bulan berjalan', 'items' => ['Angka sampai saat dibaca; jurnal bulan ini masih bertambah.']];
        }
        if ($data['drafts']) {
            $warnings[] = ['key' => 'drafts', 'label' => 'Jurnal draft belum masuk angka', 'items' => collect($data['drafts'])
                ->map(fn ($count, $company) => "{$label($company)}: {$count} jurnal draft")->sort()->values()->all()];
        }
        if ($data['sessions']) {
            $tz = config('app.display_timezone');
            $warnings[] = ['key' => 'sessions', 'label' => 'Sesi kasir belum ditutup: penjualannya belum dijurnal', 'items' => collect($data['sessions'])
                ->map(fn ($s) => "{$label($s['company'])}: {$s['name']}".($s['start_at'] ? ', dibuka '.CarbonImmutable::parse($s['start_at'], 'UTC')->setTimezone($tz)->format('d/m H.i') : ''))
                ->sort()->values()->all()];
        }
        if ($data['pb1']['taxes'] && ! $data['pb1']['accounts']) {
            $warnings[] = ['key' => 'pb1_account', 'label' => 'Pajak PB1 belum punya akun hutang di Odoo', 'items' => [
                implode(', ', $data['pb1']['taxes']).': PB1 tercatat sebagai penjualan, dan PB1 terutang tidak terbaca.',
            ]];
        }
        $unlinked = $outlets->reject(fn (Outlet $o) => $this->companiesOfOutlet($o))->pluck('name');
        if ($unlinked->isNotEmpty()) {
            $warnings[] = ['key' => 'unlinked', 'label' => 'Outlet belum terhubung ke Odoo', 'items' => $unlinked->values()->all()];
        }

        return $warnings;
    }

    /** The name for a company: its outlet(s), the head office, or Odoo's name. */
    public function companyLabel(array $data, Collection $outlets, ?int $company): string
    {
        $names = $outlets->filter(fn (Outlet $o) => in_array($company, $this->companiesOfOutlet($o), true))->pluck('name');
        if ($names->isNotEmpty()) {
            return $names->sort()->implode(', ');
        }
        $found = $data['companies'][$company] ?? null;

        return $found ? ($found['head'] ? $this->headLabel(collect([$found])) : $found['name']) : "Perusahaan Odoo #{$company}";
    }

    /** @return array<string, list<int>> the companies grouped under their label (an outlet with a POS company has two) */
    public function groupsByLabel(array $data, Collection $outlets, array $companies): array
    {
        $groups = [];
        foreach ($companies as $company) {
            $groups[$this->companyLabel($data, $outlets, $company)][] = $company;
        }

        return $groups;
    }

    /** @return list<int> */
    public function companiesOfOutlet(Outlet $outlet): array
    {
        return array_values(array_filter([$outlet->odoo_company_id, $outlet->odoo_pos_company_id]));
    }

    private function headLabel(Collection $heads): string
    {
        return $heads->pluck('name')->implode(', ').' (kantor pusat)';
    }

    private function section(string $type): string
    {
        return match (true) {
            str_starts_with($type, 'asset') => 'aset',
            str_starts_with($type, 'liability') => 'kewajiban',
            str_starts_with($type, 'equity') => 'ekuitas',
            in_array($type, ['income', 'income_other'], true) => 'pendapatan',
            $type === 'expense_direct_cost' => 'hpp',
            in_array($type, ['expense', 'expense_depreciation'], true) => 'beban',
            default => 'lain',
        };
    }

    private function row(?string $code, string $name, float $opening, float $debit, float $credit): array
    {
        return [
            'code' => $code,
            'name' => $name,
            'opening' => $this->money($opening),
            'debit' => $this->money($debit),
            'credit' => $this->money($credit),
            'closing' => $this->money($opening + $debit - $credit),
        ];
    }

    private function totals(array $rows): array
    {
        $totals = [];
        foreach (['opening', 'debit', 'credit', 'closing'] as $field) {
            $totals[$field] = $this->money(array_sum(array_column($rows, $field)));
        }

        return $totals;
    }

    /** Rupiah to the sen, without a negative zero. */
    private function money(float $amount): float
    {
        return round($amount, 2) + 0.0;
    }
}
