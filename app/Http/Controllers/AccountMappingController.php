<?php

namespace App\Http\Controllers;

use App\BackOffice\FinanceReport;
use App\BackOffice\ProfitAndLoss;
use App\Models\AccountMapping;
use App\Models\Outlet;
use App\Odoo\OdooException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office "Pemetaan akun" for the management profit and loss: every Odoo income and expense account the tenant's
 * companies use, with the restaurant line it goes to (automatic, or as back office set it). Only stored in the app.
 */
class AccountMappingController extends Controller
{
    public function index(FinanceReport $report): Response
    {
        Gate::authorize('decide-submissions');
        $mappings = AccountMapping::with('updatedBy:id,name')->get()->keyBy('odoo_account_id');
        $error = null;
        try {
            $accounts = $report->accounts($this->outlets(), request()->boolean('segar'));
        } catch (OdooException $e) {
            [$accounts, $error] = [[], $e->getMessage()];
        }

        return Inertia::render('keuangan/Akun', [
            'groups' => collect(ProfitAndLoss::GROUPS)->map(fn ($g) => $g['label']),
            'lines' => collect(ProfitAndLoss::LINES)->map(fn ($l) => ['label' => $l[0], 'group' => $l[1]]),
            'types' => ProfitAndLoss::TYPE_LABELS,
            'accounts' => array_map(function (array $a) use ($mappings) {
                $set = $mappings->get($a['id']);
                $auto = ProfitAndLoss::automaticLine($a['code'], $a['type']);
                $line = $set && isset(ProfitAndLoss::LINES[$set->line]) ? $set->line : $auto;

                return [...$a, 'line' => $line, 'auto' => $auto,
                    'set_by' => $set?->updatedBy?->name, 'set_at' => $set?->updated_at?->setTimezone(config('app.display_timezone'))->format('d/m/Y H.i')];
            }, $accounts),
            'error' => $error,
        ]);
    }

    /** Puts one account on a line; an empty line puts it back on the automatic one. */
    public function store(Request $request, FinanceReport $report): RedirectResponse
    {
        Gate::authorize('decide-submissions');
        $data = $request->validate([
            'account' => ['required', 'integer'],
            'line' => ['nullable', 'string', Rule::in(array_keys(ProfitAndLoss::LINES))],
        ]);
        try {
            $known = collect($report->accounts($this->outlets()))->pluck('id');
        } catch (OdooException $e) {
            throw ValidationException::withMessages(['account' => 'Daftar akun Odoo tidak terbaca: '.$e->getMessage()]);
        }
        // An account id from the browser counts only when it is an income or expense account of the tenant's companies.
        if (! $known->contains((int) $data['account'])) {
            throw ValidationException::withMessages(['account' => 'Akun ini bukan akun pendapatan atau beban perusahaan Anda.']);
        }

        if (empty($data['line'])) {
            AccountMapping::where('odoo_account_id', $data['account'])->delete();
        } else {
            AccountMapping::updateOrCreate(['odoo_account_id' => $data['account']], ['line' => $data['line'], 'updated_by' => $request->user()->id]);
        }

        return back()->with('success', 'Pemetaan akun disimpan.');
    }

    private function outlets()
    {
        return Outlet::orderBy('name')->get(['id', 'name', 'odoo_company_id', 'odoo_pos_company_id']);
    }
}
