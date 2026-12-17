<?php

use App\Models\User;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use Carbon\Carbon;

// Back office "Keuangan" (L1): the month's trial balance per branch and PB1 per outlet, read from posted Odoo journal
// items. The app books nothing; it only reads.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00', 'Asia/Jakarta'));
    $this->odoo = new FakeOdooGateway;
    $this->app->instance(OdooGateway::class, $this->odoo);
    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo', 'odoo_company_id' => 24]);
    $this->bali = makeOutlet($this->t, ['name' => 'Obonk Bali', 'odoo_company_id' => 25]);

    $o = $this->odoo;
    $o->records['res.company'] = [
        1 => ['id' => 1, 'name' => 'PT Koki', 'parent_id' => false, 'fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31],
        24 => ['id' => 24, 'name' => 'OBONK SOLO', 'parent_id' => [1, 'PT Koki'], 'fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31],
        25 => ['id' => 25, 'name' => 'OBONK BALI', 'parent_id' => [1, 'PT Koki'], 'fiscalyear_last_month' => '12', 'fiscalyear_last_day' => 31],
    ];
    $o->records['account.account'] = [
        10 => ['id' => 10, 'code' => '11110002', 'name' => 'Tunai', 'account_type' => 'asset_cash'],
        20 => ['id' => 20, 'code' => '21230010', 'name' => 'Hutang PB1', 'account_type' => 'liability_current'],
        30 => ['id' => 30, 'code' => '41000010', 'name' => 'Penjualan', 'account_type' => 'income'],
        40 => ['id' => 40, 'code' => '51000010', 'name' => 'Harga Pokok Penjualan', 'account_type' => 'expense_direct_cost'],
    ];
    $o->records['account.tax'] = [
        7 => ['id' => 7, 'name' => 'PB1 10%', 'type_tax_use' => 'sale', 'amount' => 10.0, 'company_id' => [1, 'PT Koki']],
        8 => ['id' => 8, 'name' => 'PB1 10% dibebaskan 0%', 'type_tax_use' => 'sale', 'amount' => 0.0, 'company_id' => [1, 'PT Koki']],
    ];
    $o->records['account.tax.repartition.line'] = [
        70 => ['id' => 70, 'tax_id' => [7, 'PB1 10%'], 'repartition_type' => 'tax', 'account_id' => [20, 'Hutang PB1']],
        71 => ['id' => 71, 'tax_id' => [7, 'PB1 10%'], 'repartition_type' => 'base', 'account_id' => false],
    ];

    // A posted journal item; credit lines as negative balance, like Odoo.
    $this->line = function (int $company, int $account, string $date, float $debit, float $credit, array $extra = []) {
        $id = count($this->odoo->records['account.move.line'] ?? []) + 1;
        $this->odoo->records['account.move.line'][$id] = [
            'id' => $id, 'company_id' => [$company, "C{$company}"], 'account_id' => [$account, "A{$account}"], 'date' => $date,
            'parent_state' => 'posted', 'debit' => $debit, 'credit' => $credit, 'balance' => $debit - $credit,
            'tax_line_id' => false, 'tax_base_amount' => 0.0, ...$extra,
        ];
    };
    // A cashier sale: cash in, sales and PB1 out.
    $this->sale = function (int $company, string $date, float $amount) {
        ($this->line)($company, 10, $date, $amount * 1.1, 0);
        ($this->line)($company, 30, $date, 0, $amount);
        ($this->line)($company, 20, $date, 0, $amount * 0.1, ['tax_line_id' => [7, 'PB1 10%'], 'tax_base_amount' => -$amount]);
    };

    ($this->sale)(24, '2025-12-20', 100000);   // last fiscal year
    ($this->sale)(24, '2026-11-10', 200000);   // earlier this year
    ($this->sale)(24, '2026-12-05', 300000);   // this month
    ($this->sale)(25, '2026-12-06', 50000);
    ($this->line)(24, 20, '2026-12-10', 20000, 0); // November PB1 paid to the city
    ($this->line)(24, 10, '2026-12-10', 0, 20000);
    ($this->line)(1, 40, '2026-12-11', 7000, 0);    // head office cost
    ($this->line)(1, 10, '2026-12-11', 0, 7000);
    ($this->line)(24, 30, '2026-12-12', 0, 999, ['parent_state' => 'draft']); // not posted: left out
    ($this->line)(24, 10, '2026-12-12', 999, 0, ['parent_state' => 'draft']);
});

/** The rows of one section of the trial balance, by account code. */
function trialRows(array $props, string $section): array
{
    $found = collect($props['trial']['sections'])->firstWhere('key', $section);

    return collect($found['rows'] ?? [])->keyBy(fn ($r) => $r['code'] ?? $r['name'])->all();
}

it('shows the month\'s trial balance of all branches together, balanced', function () {
    $page = $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertOk()
        ->assertInertia(fn ($page) => $page->component('keuangan/Index')
            ->where('month', '2026-12')->where('cabang', null)->where('error', null)
            ->where('trial.balanced', true)
            ->where('trial.totals.debit', 412000)->where('trial.totals.credit', 412000)
            ->where('trial.totals.opening', 0)->where('trial.totals.closing', 0));
    $props = $page->viewData('page')['props'];

    expect(trialRows($props, 'aset')['11110002'])->toMatchArray(['name' => 'Tunai', 'opening' => 330000.0, 'debit' => 385000.0, 'credit' => 27000.0, 'closing' => 688000.0])
        ->and(trialRows($props, 'kewajiban')['21230010'])->toMatchArray(['opening' => -30000.0, 'debit' => 20000.0, 'credit' => 35000.0, 'closing' => -45000.0])
        // Income and expenses start the fiscal year at zero; earlier years go to one equity line.
        ->and(trialRows($props, 'pendapatan')['41000010'])->toMatchArray(['opening' => -200000.0, 'credit' => 350000.0, 'closing' => -550000.0])
        ->and(trialRows($props, 'hpp')['51000010'])->toMatchArray(['opening' => 0.0, 'debit' => 7000.0, 'closing' => 7000.0])
        ->and(collect(trialRows($props, 'ekuitas'))->first())->toMatchArray(['code' => null, 'opening' => -100000.0, 'closing' => -100000.0]);
});

it('shows one branch, or the head office alone', function () {
    $page = $this->actingAs($this->t['user'])->get("/keuangan?bulan=2026-12&cabang={$this->t['outlet']->id}")
        ->assertInertia(fn ($page) => $page->where('cabang', (string) $this->t['outlet']->id)->where('trial.balanced', true));
    $props = $page->viewData('page')['props'];
    expect(trialRows($props, 'aset')['11110002'])->toMatchArray(['opening' => 330000.0, 'debit' => 330000.0, 'credit' => 20000.0, 'closing' => 640000.0])
        ->and(trialRows($props, 'pendapatan')['41000010']['closing'])->toBe(-500000.0)
        ->and(trialRows($props, 'hpp'))->toBe([]);

    $page = $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12&cabang=pusat')
        ->assertInertia(fn ($page) => $page->where('cabang', 'pusat')->where('trial.balanced', true)
            ->where('scopes', fn ($scopes) => collect($scopes)->pluck('label')->contains('PT Koki (kantor pusat)')));
    $props = $page->viewData('page')['props'];
    expect(trialRows($props, 'aset')['11110002']['closing'])->toBe(-7000.0)
        ->and(trialRows($props, 'hpp')['51000010']['closing'])->toBe(7000.0)
        ->and(trialRows($props, 'pendapatan'))->toBe([]);
});

it('shows PB1 per outlet: owed at the start, collected on sales, paid, and owed at the end', function () {
    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertInertia(fn ($page) => $page
        ->where('pb1.accounts', ['21230010 Hutang PB1'])
        ->has('pb1.rows', 2)
        ->where('pb1.rows.0.label', 'Obonk Bali')
        ->where('pb1.rows.0.base', 50000)->where('pb1.rows.0.collected', 5000)->where('pb1.rows.0.closing', 5000)
        ->where('pb1.rows.1.label', 'Obonk Solo')
        ->where('pb1.rows.1.opening', 30000)->where('pb1.rows.1.base', 300000)->where('pb1.rows.1.collected', 30000)
        ->where('pb1.rows.1.paid', 20000)->where('pb1.rows.1.closing', 40000)
        ->where('pb1.totals.collected', 35000)->where('pb1.totals.closing', 45000));
});

it('warns that the month is not final while entries are draft or cashier sessions are open', function () {
    $this->odoo->records['account.move'][5] = ['id' => 5, 'company_id' => [24, 'OBONK SOLO'], 'state' => 'draft', 'date' => '2026-12-12'];
    $this->odoo->records['account.move'][6] = ['id' => 6, 'company_id' => [99, 'LAIN'], 'state' => 'draft', 'date' => '2026-12-12'];
    $this->odoo->records['pos.session'][9] = ['id' => 9, 'name' => 'POS OBONK SOLO/00009', 'state' => 'opened',
        'company_id' => [24, 'OBONK SOLO'], 'config_id' => [5, 'POS OBONK SOLO'], 'start_at' => '2026-12-17 01:00:00'];

    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertInertia(fn ($page) => $page
        ->where('warnings', fn ($warnings) => collect($warnings)->pluck('key')->sort()->values()->all() === ['current', 'drafts', 'sessions'])
        ->where('warnings', fn ($warnings) => collect($warnings)->firstWhere('key', 'drafts')['items'] === ['Obonk Solo: 1 jurnal draft'])
        ->where('warnings', fn ($warnings) => str_contains(collect($warnings)->firstWhere('key', 'sessions')['items'][0], 'POS OBONK SOLO/00009')));

    // A past month: the draft and the session opened in December do not touch it.
    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-11')->assertInertia(fn ($page) => $page->where('warnings', []));
});

it('warns when the PB1 tax has no payable account, and still counts what was collected', function () {
    $this->odoo->records['account.tax.repartition.line'][70]['account_id'] = false;

    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertInertia(fn ($page) => $page
        ->where('pb1.accounts', [])
        ->where('pb1.totals.collected', 35000)
        ->where('warnings', fn ($warnings) => collect($warnings)->pluck('key')->contains('pb1_account')));
});

it('reads Odoo once for a few minutes, and again on request', function () {
    $this->actingAs($this->t['user'])->get("/keuangan?bulan=2026-12&cabang={$this->t['outlet']->id}")->assertOk();
    $calls = count($this->odoo->calls);
    $this->actingAs($this->t['user'])->get("/keuangan?bulan=2026-12&cabang={$this->bali->id}")->assertOk();
    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertOk();
    expect(count($this->odoo->calls))->toBe($calls);

    ($this->line)(25, 30, '2026-12-14', 0, 1000);
    ($this->line)(25, 10, '2026-12-14', 1000, 0);
    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12&segar=1')
        ->assertInertia(fn ($page) => $page->where('trial.totals.debit', 413000));
    expect(count($this->odoo->calls))->toBeGreaterThan($calls);
});

it('reads Odoo with the tenant\'s companies only, head office first', function () {
    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertOk();

    $contexts = collect($this->odoo->contexts)->filter(fn ($c) => isset($c['allowed_company_ids']));
    expect($contexts)->not->toBeEmpty()
        ->and($contexts->every(fn ($c) => $c['allowed_company_ids'] === [1, 24, 25]))->toBeTrue();
});

it('downloads the trial balance per branch and the PB1 table as CSV', function () {
    $csv = $this->actingAs($this->t['user'])->get('/keuangan/unduh?bulan=2026-12&jenis=neraca')->assertOk()->streamedContent();
    expect($csv)->toContain('Cabang,Kelompok,Kode,Akun,"Saldo awal",Debit,Kredit,"Saldo akhir"')
        ->and($csv)->toContain('"Obonk Solo",Aset,11110002,Tunai,330000,330000,20000,640000')
        ->and($csv)->toContain('"PT Koki (kantor pusat)",Aset,11110002,Tunai,0,0,7000,-7000');

    $csv = $this->actingAs($this->t['user'])->get('/keuangan/unduh?bulan=2026-12&jenis=pb1')->assertOk()->streamedContent();
    expect($csv)->toContain('Outlet,"Saldo awal","Penjualan kena PB1","PB1 dipungut","Disetor atau koreksi","Saldo akhir"')
        ->and($csv)->toContain('"Obonk Solo",30000,300000,30000,20000,40000');
});

it('shows Odoo\'s error on the page instead of failing', function () {
    $this->odoo->denied = ['account.move.line'];

    $this->actingAs($this->t['user'])->get('/keuangan?bulan=2026-12')->assertOk()
        ->assertInertia(fn ($page) => $page->where('error', fn ($e) => str_contains($e, 'account.move.line'))->where('trial', null));
    $this->actingAs($this->t['user'])->get('/keuangan/unduh?bulan=2026-12')->assertStatus(503);
});

it('is only for back office and admin', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->get('/keuangan')->assertForbidden();
    $this->actingAs($viewer)->get('/keuangan/unduh')->assertForbidden();
});
