<?php

use App\Models\AccountMapping;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;

// One tenant's account mapping (the restaurant line an Odoo account goes to) never changes another tenant's profit
// and loss, never shows on another tenant's mapping page, and cannot be overwritten from another tenant.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00', 'Asia/Jakarta'));
    $this->odoo = new FakeOdooGateway;
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->a['outlet']->update(['odoo_company_id' => 24]);
    $this->b['outlet']->update(['odoo_company_id' => 77]);

    $fy = ['fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31];
    $this->odoo->records['res.company'] = [
        24 => ['id' => 24, 'name' => 'OBONK SOLO', 'parent_id' => false, ...$fy],
        77 => ['id' => 77, 'name' => 'RESTO LAIN', 'parent_id' => false, ...$fy],
    ];
    $this->odoo->records['account.account'] = [
        10 => ['id' => 10, 'code' => '11110002', 'name' => 'Tunai', 'account_type' => 'asset_cash', 'active' => true],
        30 => ['id' => 30, 'code' => '41000010', 'name' => 'Sales', 'account_type' => 'income', 'active' => true],
    ];
    foreach ([[1, 24, 10, 100.0], [2, 24, 30, -100.0]] as [$id, $company, $account, $balance]) {
        $this->odoo->records['account.move.line'][$id] = ['id' => $id, 'company_id' => [$company, 'C'], 'account_id' => [$account, 'A'],
            'date' => '2026-12-05', 'parent_state' => 'posted', 'debit' => max($balance, 0), 'credit' => max(-$balance, 0), 'balance' => $balance,
            'tax_line_id' => false, 'tax_base_amount' => 0.0];
    }
    $this->mappingOfB = app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => AccountMapping::create([
        'odoo_account_id' => 30, 'line' => 'penjualan_minuman', 'updated_by' => $this->b['user']->id,
    ]));
});

it('does not use another tenant\'s mapping in the profit and loss', function () {
    $response = $this->actingAs($this->a['user'])->get("/keuangan?bulan=2026-12&cabang={$this->a['outlet']->id}")->assertOk();
    $rows = collect($response->viewData('page')['props']['pnl']['rows'])->keyBy('key');

    expect($rows['penjualan']['values'])->toBe([100, 0])
        ->and($rows)->not->toHaveKey('penjualan_minuman');
});

it('does not show another tenant\'s mapping on the mapping page', function () {
    $this->actingAs($this->a['user'])->get('/keuangan/akun')->assertOk()
        ->assertInertia(fn ($page) => $page->has('accounts', 1)
            ->where('accounts.0', fn ($a) => $a['line'] === 'penjualan' && $a['set_by'] === null));
});

it('keeps another tenant\'s mapping when the same account is mapped', function () {
    $this->actingAs($this->a['user'])->post('/keuangan/akun', ['account' => 30, 'line' => 'penjualan_makanan'])->assertRedirect();
    $this->actingAs($this->a['user'])->post('/keuangan/akun', ['account' => 30, 'line' => ''])->assertRedirect();

    expect(AccountMapping::withoutTenancy()->find($this->mappingOfB->id))
        ->toMatchArray(['tenant_id' => $this->b['tenant']->id, 'line' => 'penjualan_minuman']);
});
