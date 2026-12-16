<?php

use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use Carbon\Carbon;

// The finance page reads Odoo with one tenant's companies only, a branch id from the browser cannot reach another
// tenant's outlet, and one tenant's cached figures are never shown to another.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00', 'Asia/Jakarta'));
    $this->odoo = new FakeOdooGateway;
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->a['outlet']->update(['odoo_company_id' => 24]);
    $this->b['outlet']->update(['odoo_company_id' => 77]);

    $this->odoo->records['res.company'] = [
        1 => ['id' => 1, 'name' => 'PT Koki', 'parent_id' => false, 'fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31],
        24 => ['id' => 24, 'name' => 'OBONK SOLO', 'parent_id' => [1, 'PT Koki'], 'fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31],
        70 => ['id' => 70, 'name' => 'PT Lain', 'parent_id' => false, 'fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31],
        77 => ['id' => 77, 'name' => 'RESTO LAIN', 'parent_id' => [70, 'PT Lain'], 'fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31],
    ];
    $this->odoo->records['account.account'] = [
        10 => ['id' => 10, 'code' => '11110002', 'name' => 'Tunai', 'account_type' => 'asset_cash'],
        30 => ['id' => 30, 'code' => '41000010', 'name' => 'Penjualan', 'account_type' => 'income'],
    ];
    $line = function (int $id, int $company, int $account, float $balance) {
        $this->odoo->records['account.move.line'][$id] = ['id' => $id, 'company_id' => [$company, 'C'], 'account_id' => [$account, 'A'],
            'date' => '2026-12-05', 'parent_state' => 'posted', 'debit' => max($balance, 0), 'credit' => max(-$balance, 0), 'balance' => $balance,
            'tax_line_id' => false, 'tax_base_amount' => 0.0];
    };
    $line(1, 24, 10, 100.0);
    $line(2, 24, 30, -100.0);
    $line(3, 77, 10, 5000.0);
    $line(4, 77, 30, -5000.0);
});

it('reads only the tenant\'s own companies and their head office', function () {
    $this->actingAs($this->a['user'])->get('/keuangan?bulan=2026-12')
        ->assertInertia(fn ($page) => $page->where('trial.totals.debit', 100)
            ->where('scopes', fn ($scopes) => ! collect($scopes)->pluck('label')->contains('PT Lain (kantor pusat)')));

    $companies = collect($this->odoo->contexts)->pluck('allowed_company_ids')->filter()->flatten()->unique()->sort()->values()->all();
    expect($companies)->toBe([1, 24]);
});

it('ignores another tenant\'s outlet as the branch', function () {
    $this->actingAs($this->a['user'])->get("/keuangan?bulan=2026-12&cabang={$this->b['outlet']->id}")
        ->assertInertia(fn ($page) => $page->where('cabang', null)->where('trial.totals.debit', 100));
    $csv = $this->actingAs($this->a['user'])->get("/keuangan/unduh?bulan=2026-12&jenis=neraca&cabang={$this->b['outlet']->id}")
        ->assertOk()->streamedContent();
    expect($csv)->toContain(',100,')->not->toContain('5000');
});

it('does not hand one tenant\'s cached figures to another', function () {
    $this->actingAs($this->a['user'])->get('/keuangan?bulan=2026-12')->assertInertia(fn ($page) => $page->where('trial.totals.debit', 100));
    $this->actingAs($this->b['user'])->get('/keuangan?bulan=2026-12')->assertInertia(fn ($page) => $page->where('trial.totals.debit', 5000));
});
