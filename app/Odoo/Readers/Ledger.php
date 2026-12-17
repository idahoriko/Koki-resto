<?php

namespace App\Odoo\Readers;

use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use Carbon\CarbonImmutable;

/**
 * Read-only: one month of a tenant's posted Odoo journal items, for the back office finance page
 * (App\BackOffice\FinanceReport). The companies read are the tenant's outlet companies and their head office (the
 * parent company), never others. Odoo stays the only ledger: nothing is written.
 *
 * Journal items are summed in Odoo (formatted_read_group, Odoo 19+; read_group no longer takes "fields") per account
 * and company: the month, everything before it, and everything before the fiscal year, so income and expense accounts
 * start the year at zero. Also the PB1 tax lines, entries still in draft, and cashier sessions not closed.
 */
class Ledger
{
    /** Odoo account types whose balance starts again at zero each fiscal year (Odoo carries them to equity). */
    public const PROFIT_AND_LOSS = ['income', 'income_other', 'expense', 'expense_depreciation', 'expense_direct_cost'];

    public function __construct(private OdooGateway $odoo) {}

    /**
     * @param  list<int>  $outletCompanies  the Odoo companies of the tenant's outlets
     * @return array{from: string, to: string, fiscal_year_start: string, read_at: string,
     *     companies: array<int, array{id: int, name: string, head: bool}>,
     *     accounts: array<int, array{code: string, name: string, type: string}>,
     *     moves: list<array{account: int, company: int, debit: float, credit: float, balance: float}>,
     *     before: list<array{account: int, company: int, balance: float}>,
     *     before_year: list<array{account: int, company: int, balance: float}>,
     *     pb1: array{taxes: list<string>, accounts: list<int>, lines: list<array{company: int, account: ?int, balance: float, base: float}>},
     *     drafts: array<int, int>, sessions: list<array{name: string, company: int, start_at: ?string}>}
     */
    public function month(array $outletCompanies, CarbonImmutable $month): array
    {
        [$companies, $headIds, $heads, $branches] = $this->companies($outletCompanies);
        $ids = array_map(fn ($c) => (int) $c['id'], $companies);
        $context = ['allowed_company_ids' => $ids];

        $from = $month->startOfMonth();
        $to = $month->endOfMonth();
        $yearStart = $this->fiscalYearStart($heads[0] ?? $branches[0], $from);
        $posted = [['parent_state', '=', 'posted'], ['company_id', 'in', $ids]];
        $inMonth = [['date', '>=', $from->toDateString()], ['date', '<=', $to->toDateString()]];
        $balances = fn (array $domain) => array_map(fn ($g) => [
            'account' => $this->id($g['account_id']), 'company' => $this->id($g['company_id']), 'balance' => (float) $g['balance:sum'],
        ], $this->group('account.move.line', [...$posted, ...$domain], ['account_id', 'company_id'], ['balance:sum'], $context));

        $moves = array_map(fn ($g) => [
            'account' => $this->id($g['account_id']), 'company' => $this->id($g['company_id']),
            'debit' => (float) $g['debit:sum'], 'credit' => (float) $g['credit:sum'], 'balance' => (float) $g['balance:sum'],
        ], $this->group('account.move.line', [...$posted, ...$inMonth], ['account_id', 'company_id'], ['debit:sum', 'credit:sum', 'balance:sum'], $context));
        $before = $balances([['date', '<', $from->toDateString()]]);
        $beforeYear = $yearStart->lt($from) ? $balances([['date', '<', $yearStart->toDateString()]]) : $before;

        $pb1 = $this->pb1($posted, $inMonth, $context);
        $accountIds = array_values(array_unique([...array_column($moves, 'account'), ...array_column($before, 'account'), ...$pb1['accounts']]));
        $accounts = [];
        if ($accountIds) {
            // Archived accounts may still carry balances.
            foreach ($this->odoo->searchRead('account.account', [['id', 'in', $accountIds]], ['code', 'name', 'account_type'], 0, [...$context, 'active_test' => false]) as $a) {
                $accounts[(int) $a['id']] = ['code' => (string) $a['code'], 'name' => (string) $a['name'], 'type' => (string) $a['account_type']];
            }
        }

        $drafts = [];
        foreach ($this->group('account.move', [['state', '=', 'draft'], ['company_id', 'in', $ids], ...$inMonth], ['company_id'], ['__count'], $context) as $g) {
            $drafts[$this->id($g['company_id'])] = (int) $g['__count'];
        }
        // Sessions opened before the month's last day ended (local time; Odoo keeps datetimes in UTC).
        $lastMoment = $to->setTimezone(config('app.display_timezone'))->endOfDay()->utc()->format('Y-m-d H:i:s');
        $sessions = array_map(fn ($s) => [
            'name' => (string) $s['name'], 'company' => $this->id($s['company_id']), 'start_at' => $s['start_at'] ?: null,
        ], $this->odoo->searchRead('pos.session', [['state', '!=', 'closed'], ['company_id', 'in', $ids], ['start_at', '<=', $lastMoment]],
            ['name', 'company_id', 'start_at'], 0, $context));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'fiscal_year_start' => $yearStart->toDateString(),
            'read_at' => now()->toIso8601String(),
            'companies' => collect($companies)->mapWithKeys(fn ($c) => [(int) $c['id'] => [
                'id' => (int) $c['id'], 'name' => (string) $c['name'], 'head' => in_array((int) $c['id'], $headIds, true),
            ]])->all(),
            'accounts' => $accounts,
            'moves' => $moves,
            'before' => $before,
            'before_year' => $beforeYear,
            'pb1' => $pb1,
            'drafts' => $drafts,
            'sessions' => $sessions,
        ];
    }

    /**
     * The income and expense accounts the tenant's companies can use, archived ones too (they may carry balances), by
     * code: for the profit and loss account mapping.
     *
     * @param  list<int>  $outletCompanies
     * @return list<array{id: int, code: string, name: string, type: string, active: bool}>
     */
    public function profitAndLossAccounts(array $outletCompanies): array
    {
        [$companies] = $this->companies($outletCompanies);
        $context = ['allowed_company_ids' => array_map(fn ($c) => (int) $c['id'], $companies), 'active_test' => false];
        $accounts = array_map(fn ($a) => [
            'id' => (int) $a['id'], 'code' => (string) $a['code'], 'name' => (string) $a['name'], 'type' => (string) $a['account_type'],
            'active' => (bool) ($a['active'] ?? true),
        ], $this->odoo->searchRead('account.account', [['account_type', 'in', self::PROFIT_AND_LOSS]], ['code', 'name', 'account_type', 'active'], 0, $context));
        usort($accounts, fn ($a, $b) => strcmp($a['code'], $b['code']) ?: $a['id'] <=> $b['id']);

        return $accounts;
    }

    /**
     * The outlet companies and their parents (the head office), head office first: Odoo gives account codes in the first
     * allowed company, and branches share its chart.
     *
     * @param  list<int>  $outletCompanies
     * @return array{0: list<array<string, mixed>>, 1: list<int>, 2: list<array<string, mixed>>, 3: list<array<string, mixed>>} all, head ids, heads, branches
     */
    private function companies(array $outletCompanies): array
    {
        $outletCompanies = array_values(array_unique(array_filter(array_map('intval', $outletCompanies))));
        if (! $outletCompanies) {
            throw new OdooException('Belum ada outlet yang terhubung ke perusahaan Odoo. Jalankan php artisan odoo:sinkron-outlet.');
        }

        $fields = ['name', 'parent_id', 'fiscalyear_last_month', 'fiscalyear_last_day'];
        $branches = $this->odoo->searchRead('res.company', [['id', 'in', $outletCompanies]], $fields);
        $headIds = array_values(array_diff(array_unique(array_filter(array_map(fn ($c) => $this->id($c['parent_id'] ?? false), $branches))), $outletCompanies));
        $heads = $headIds ? $this->odoo->searchRead('res.company', [['id', 'in', $headIds]], $fields) : [];
        $byId = fn (array $a, array $b) => $a['id'] <=> $b['id'];
        usort($heads, $byId);
        usort($branches, $byId);

        return [[...$heads, ...$branches], $headIds, $heads, $branches];
    }

    /** The sales taxes named PB1 (the 0% stand-in of staging's "Tanpa PB1" left out), their payable accounts, and the month's PB1 lines. */
    private function pb1(array $posted, array $inMonth, array $context): array
    {
        $taxes = $this->odoo->searchRead('account.tax', [['type_tax_use', '=', 'sale'], ['name', 'ilike', 'PB1'], ['amount', '>', 0]], ['name'], 0, $context);
        $taxIds = array_map(fn ($t) => (int) $t['id'], $taxes);
        if (! $taxIds) {
            return ['taxes' => [], 'accounts' => [], 'lines' => []];
        }

        $repartition = $this->odoo->searchRead('account.tax.repartition.line', [['tax_id', 'in', $taxIds], ['repartition_type', '=', 'tax']], ['account_id'], 0, $context);
        $lines = $this->group('account.move.line', [...$posted, ...$inMonth, ['tax_line_id', 'in', $taxIds]], ['company_id', 'account_id'],
            ['balance:sum', 'tax_base_amount:sum'], $context);

        return [
            'taxes' => array_map(fn ($t) => (string) $t['name'], $taxes),
            'accounts' => array_values(array_unique(array_filter(array_map(fn ($r) => $this->id($r['account_id']), $repartition)))),
            'lines' => array_map(fn ($g) => [
                'company' => $this->id($g['company_id']), 'account' => $this->id($g['account_id']),
                'balance' => (float) $g['balance:sum'], 'base' => (float) $g['tax_base_amount:sum'],
            ], $lines),
        ];
    }

    /** The first day of the fiscal year the month is in, from the company's fiscal year end (31 December by default). */
    private function fiscalYearStart(array $company, CarbonImmutable $from): CarbonImmutable
    {
        $month = (int) ($company['fiscalyear_last_month'] ?? 12) ?: 12;
        $day = (int) ($company['fiscalyear_last_day'] ?? 31) ?: 31;
        $end = function (int $year) use ($month, $day, $from) {
            $first = CarbonImmutable::create($year, $month, 1, 0, 0, 0, $from->getTimezone());

            return $first->day(min($day, $first->daysInMonth));
        };
        $thisYear = $end($from->year);

        return ($from->toDateString() > $thisYear->toDateString() ? $thisYear : $end($from->year - 1))->addDay();
    }

    /** @return list<array<string, mixed>> */
    private function group(string $model, array $domain, array $groupby, array $aggregates, array $context): array
    {
        return $this->odoo->call($model, 'formatted_read_group', [], [
            'domain' => $domain, 'groupby' => $groupby, 'aggregates' => $aggregates, 'context' => $context,
        ]) ?? [];
    }

    /** A many2one as Odoo returns it ([id, name], an id, or false) as an id. */
    private function id(mixed $value): ?int
    {
        return match (true) {
            is_array($value) && isset($value[0]) => (int) $value[0],
            is_int($value) => $value,
            default => null,
        };
    }
}
