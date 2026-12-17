<?php

use App\Models\AccountMapping;
use App\Models\GuestOrderCancellation;
use App\Models\User;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;

// Finance stage L2: the restaurant profit and loss per outlet per month, from posted Odoo journal items mapped to
// restaurant lines (by account code, or as back office sets), with % of net sales, last month beside it, and what the
// app knows that the ledger may not (waste, stock count differences, cancellations).

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00', 'Asia/Jakarta'));
    $this->odoo = new FakeOdooGateway;
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo', 'odoo_company_id' => 24]);
    $this->bali = makeOutlet($this->t, ['name' => 'Obonk Bali', 'odoo_company_id' => 25]);

    $o = $this->odoo;
    $fy = ['fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31];
    $o->records['res.company'] = [
        1 => ['id' => 1, 'name' => 'PT Koki', 'parent_id' => false, ...$fy],
        24 => ['id' => 24, 'name' => 'OBONK SOLO', 'parent_id' => [1, 'PT Koki'], ...$fy],
        25 => ['id' => 25, 'name' => 'OBONK BALI', 'parent_id' => [1, 'PT Koki'], ...$fy],
    ];
    $account = fn (int $id, string $code, string $name, string $type) => [$id => ['id' => $id, 'code' => $code, 'name' => $name, 'account_type' => $type, 'active' => true]];
    $o->records['account.account'] = $account(10, '11110002', 'Tunai', 'asset_cash')
        + $account(30, '41000010', 'Sales', 'income')
        + $account(31, '42000070', 'Sales Discount', 'income')
        + $account(32, '41000020', 'Penjualan Minuman', 'income')
        + $account(40, '51000010', 'Cost of Goods Sold', 'expense_direct_cost')
        + $account(41, '51000020', 'Beban Waste Bahan', 'expense_direct_cost')
        + $account(50, '61100010', 'Employee Salary', 'expense')
        + $account(51, '63110020', 'Water, Electricity, Gas', 'expense')
        + $account(52, '65110042', 'Office Rent', 'expense')
        + $account(53, '66110999', 'Biaya Lain Outlet', 'expense')
        + $account(60, '67100090', 'Depreciation Exp - Appliances', 'expense_depreciation')
        + $account(70, '81100040', 'Other Income', 'income_other');

    // One posted entry against cash: positive = debit (a cost), negative = credit (a sale).
    $this->post = function (int $company, string $date, array $amounts) {
        foreach ($amounts + [10 => -array_sum($amounts)] as $account => $balance) {
            $id = count($this->odoo->records['account.move.line'] ?? []) + 1;
            $this->odoo->records['account.move.line'][$id] = [
                'id' => $id, 'company_id' => [$company, "C{$company}"], 'account_id' => [$account, "A{$account}"], 'date' => $date,
                'parent_state' => 'posted', 'debit' => max($balance, 0), 'credit' => max(-$balance, 0), 'balance' => $balance,
                'tax_line_id' => false, 'tax_base_amount' => 0.0,
            ];
        }
    };
    ($this->post)(24, '2026-12-10', [30 => -1000000, 31 => 50000, 40 => 300000, 41 => 20000, 50 => 150000, 51 => 50000, 60 => 10000, 70 => -5000]);
    ($this->post)(24, '2026-11-10', [30 => -800000, 40 => 280000, 50 => 150000]);
    ($this->post)(25, '2026-12-11', [30 => -500000, 40 => 200000, 52 => 100000]);
    ($this->post)(1, '2026-12-12', [50 => 70000, 53 => 30000]);
});

/** The statement's rows by key: [label, kind, values, pcts]. */
function pnlRows($response): array
{
    return collect($response->viewData('page')['props']['pnl']['rows'])->keyBy('key')->all();
}

it('shows an outlet\'s profit and loss against last month, with % of net sales', function () {
    $response = $this->actingAs($this->t['user'])->get("/keuangan?bulan=2026-12&cabang={$this->t['outlet']->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('pnl.compare', true)
            ->where('pnl.columns', [['key' => '2026-12', 'label' => 'Desember 2026'], ['key' => '2026-11', 'label' => 'November 2026']]));
    $rows = pnlRows($response);

    expect($rows['penjualan'])->toMatchArray(['label' => 'Penjualan', 'kind' => 'line', 'values' => [1000000, 800000]])
        ->and($rows['potongan']['values'])->toBe([-50000, 0])
        ->and($rows['total_penjualan'])->toMatchArray(['label' => 'Penjualan bersih', 'kind' => 'total', 'values' => [950000, 800000], 'pcts' => [100.0, 100.0]])
        ->and($rows['hpp']['values'])->toBe([300000, 280000])
        ->and($rows['waste']['values'])->toBe([20000, 0])
        ->and($rows['total_hpp'])->toMatchArray(['values' => [320000, 280000], 'pcts' => [33.7, 35.0]])
        ->and($rows['laba_kotor'])->toMatchArray(['kind' => 'profit', 'values' => [630000, 520000]])
        ->and($rows['gaji']['values'])->toBe([150000, 150000])
        ->and($rows['utilitas']['values'])->toBe([50000, 0])
        ->and($rows['laba_operasional'])->toMatchArray(['label' => 'Laba operasional', 'values' => [430000, 370000]])
        ->and($rows['penyusutan']['values'])->toBe([10000, 0])
        ->and($rows['lain_lain']['values'])->toBe([-5000, 0])
        ->and($rows['laba_bersih']['values'])->toBe([425000, 370000])
        // Lines without a figure in either month are left out; totals and profits stay.
        ->and($rows)->not->toHaveKeys(['sewa', 'selisih_stok', 'penjualan_minuman'])
        ->and($rows)->toHaveKeys(['total_operasional', 'total_tenaga_kerja']);

    $response->assertInertia(fn ($page) => $page
        ->where('pnl.kpis.0', ['key' => 'penjualan', 'label' => 'Penjualan bersih', 'value' => 950000, 'pct' => null])
        ->where('pnl.kpis.1', ['key' => 'hpp', 'label' => 'HPP (food cost)', 'value' => 320000, 'pct' => 33.7])
        ->where('pnl.kpis.3', ['key' => 'prime', 'label' => 'Prime cost (HPP + tenaga kerja)', 'value' => 470000, 'pct' => 49.5]));
});

it('shows every outlet side by side with the head office and the sum', function () {
    $response = $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertOk()
        ->assertInertia(fn ($page) => $page->where('pnl.compare', false)
            ->where('pnl.columns', [
                ['key' => 'outlet-'.$this->bali->id, 'label' => 'Obonk Bali'],
                ['key' => 'outlet-'.$this->t['outlet']->id, 'label' => 'Obonk Solo'],
                ['key' => 'pusat', 'label' => 'PT Koki (kantor pusat)'],
                ['key' => 'jumlah', 'label' => 'Jumlah'],
            ]));
    $rows = pnlRows($response);

    expect($rows['total_penjualan']['values'])->toBe([500000, 950000, 0, 1450000])
        ->and($rows['total_penjualan']['pcts'])->toBe([100.0, 100.0, null, 100.0])
        ->and($rows['sewa']['values'])->toBe([100000, 0, 0, 100000])
        ->and($rows['operasional_lain']['values'])->toBe([0, 0, 30000, 30000])
        ->and($rows['total_tenaga_kerja']['values'])->toBe([0, 150000, 70000, 220000])
        ->and($rows['laba_operasional']['values'])->toBe([200000, 430000, -100000, 530000])
        ->and($rows['laba_bersih']['values'])->toBe([200000, 425000, -100000, 525000]);
});

it('shows the head office alone against last month', function () {
    $rows = pnlRows($this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12&cabang=pusat')->assertOk());

    expect($rows['laba_operasional']['values'])->toBe([-100000, 0])
        ->and($rows['laba_operasional']['pcts'])->toBe([null, null]);
});

it('puts an account on the line back office chose, and back on the automatic line', function () {
    ($this->post)(24, '2026-12-13', [32 => -200000]);
    $rows = pnlRows($this->actingAs($this->t['user'])->get("/keuangan?bulan=2026-12&cabang={$this->t['outlet']->id}"));
    expect($rows['penjualan']['values'])->toBe([1200000, 800000]);

    $this->actingAs($this->t['user'])->post('/keuangan/akun', ['account' => 32, 'line' => 'penjualan_minuman'])->assertRedirect();
    expect(app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => AccountMapping::sole()))
        ->toMatchArray(['odoo_account_id' => 32, 'line' => 'penjualan_minuman', 'updated_by' => $this->t['user']->id]);

    $rows = pnlRows($this->actingAs($this->t['user'])->get("/keuangan?bulan=2026-12&cabang={$this->t['outlet']->id}"));
    expect($rows['penjualan']['values'])->toBe([1000000, 800000])
        ->and($rows['penjualan_minuman'])->toMatchArray(['label' => 'Penjualan minuman', 'values' => [200000, 0]]);

    $this->actingAs($this->t['user'])->post('/keuangan/akun', ['account' => 32, 'line' => ''])->assertRedirect();
    expect(app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => AccountMapping::count()))->toBe(0);
});

it('lists the income and expense accounts with their line and who set it', function () {
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => AccountMapping::create([
        'odoo_account_id' => 53, 'line' => 'perlengkapan', 'updated_by' => $this->t['user']->id,
    ]));

    $this->actingAs($this->t['user'])->get('/keuangan/akun')->assertOk()
        ->assertInertia(fn ($page) => $page->component('keuangan/Akun')
            ->has('accounts', 11)
            ->where('accounts.0', fn ($a) => $a['code'] === '41000010' && $a['line'] === 'penjualan' && $a['auto'] === 'penjualan' && $a['set_by'] === null)
            ->where('accounts', fn ($accounts) => collect($accounts)->firstWhere('code', '66110999')['line'] === 'perlengkapan'
                && collect($accounts)->firstWhere('code', '66110999')['auto'] === 'operasional_lain'
                && collect($accounts)->firstWhere('code', '66110999')['set_by'] === $this->t['user']->name)
            ->where('accounts', fn ($accounts) => collect($accounts)->firstWhere('code', '51000020')['line'] === 'waste')
            ->has('lines.penjualan_minuman'));
});

it('refuses a line it does not know, or an account that is not income or expense', function () {
    $this->actingAs($this->t['user'])->from('/keuangan/akun')->post('/keuangan/akun', ['account' => 32, 'line' => 'bonus_bos'])
        ->assertSessionHasErrors('line');
    $this->actingAs($this->t['user'])->from('/keuangan/akun')->post('/keuangan/akun', ['account' => 10, 'line' => 'penjualan'])
        ->assertSessionHasErrors('account');
    $this->actingAs($this->t['user'])->from('/keuangan/akun')->post('/keuangan/akun', ['account' => 999, 'line' => 'penjualan'])
        ->assertSessionHasErrors('account');

    expect(app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => AccountMapping::count()))->toBe(0);
});

it('sets the waste, stock count differences, and cancellations from the app beside the ledger', function () {
    makeSubmission($this->t, ['recorded_at' => now()->subDays(2), 'payload' => ['estimated_value' => 60000]]);
    makeSubmission($this->t, ['status' => 'rejected', 'recorded_at' => now()->subDays(2), 'payload' => ['estimated_value' => 40000]]);
    makeSubmission($this->t, ['recorded_at' => now()->subMonth(), 'payload' => ['estimated_value' => 99000]]);
    makeSubmission($this->t, ['type' => 'stock_count', 'status' => 'sent', 'recorded_at' => now()->subDays(3), 'payload' => ['total_value_difference' => -25000]]);
    makeSubmission($this->t, ['type' => 'stock_count', 'status' => 'held', 'recorded_at' => now()->subDays(1), 'payload' => ['total_value_difference' => -90000]]);
    $order = makeGuestOrder($this->t, makeDiningTable($this->t, ['number' => 5]), [['item_id' => makeMenuItem($this->t)->id, 'qty' => 2, 'option_ids' => [17, 20]]]);
    foreach ([['dapur', 30000], ['tamu', 20000]] as [$stage, $value]) {
        app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => GuestOrderCancellation::create([
            'outlet_id' => $this->t['outlet']->id, 'guest_order_id' => $order->id, 'stage' => $stage, 'name' => 'Sirloin', 'qty' => 1,
            'value' => $value, 'happened_at' => now()->subDay(),
        ]));
    }

    $this->actingAs($this->t['user'])->get("/keuangan?bulan=2026-12&cabang={$this->t['outlet']->id}")
        ->assertInertia(fn ($page) => $page->has('pnl.operations', 1)->where('pnl.operations.0', [
            'outlet' => 'Obonk Solo',
            'waste_app' => 60000, 'waste_odoo' => 20000,
            'count_app' => 25000, 'count_odoo' => 0,
            'cancelled' => 50000, 'cancelled_after_kitchen' => 30000,
        ]));

    // All outlets: one row each; the head office has none.
    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertInertia(fn ($page) => $page->has('pnl.operations', 2)
        ->where('pnl.operations.0.outlet', 'Obonk Bali')->where('pnl.operations.0.waste_app', 0));
    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12&cabang=pusat')->assertInertia(fn ($page) => $page->where('pnl.operations', []));
});

it('downloads the profit and loss as CSV', function () {
    $csv = $this->actingAs($this->t['user'])->get("/keuangan/unduh?bulan=2026-12&jenis=laba-rugi&cabang={$this->t['outlet']->id}")->assertOk()->streamedContent();
    expect($csv)->toContain('Baris,"Desember 2026","% penjualan","November 2026","% penjualan"')
        ->and($csv)->toContain('"Penjualan bersih",950000,100,800000,100')
        ->and($csv)->toContain('"Laba operasional",430000,45.3,370000,');

    $csv = $this->actingAs($this->t['user'])->get('/keuangan/unduh?bulan=2026-12&jenis=laba-rugi')->assertOk()->streamedContent();
    expect($csv)->toContain('"Laba operasional",200000,40,430000,45.3,-100000,,530000,36.6');
});

it('keeps the account mapping for back office and admin', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->get('/keuangan/akun')->assertForbidden();
    $this->actingAs($viewer)->post('/keuangan/akun', ['account' => 32, 'line' => 'penjualan_minuman'])->assertForbidden();
});
