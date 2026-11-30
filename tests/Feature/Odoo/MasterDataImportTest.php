<?php

use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;

// odoo:impor-data-induk writes the cleaned Odoo 12 master data (tools/odoo12/rencana_impor.py) into Odoo 20 with
// Odoo's own import method (load) and external ids, so running it again updates instead of duplicating. Costs and
// supplier prices from Odoo 12 are per Odoo 12 unit (mostly PCS) and are converted to the new stock unit here.

beforeEach(function () {
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['res.company'] = [
        1 => ['id' => 1, 'name' => 'PT Koki', 'currency_id' => [12, 'IDR']],
        2 => ['id' => 2, 'name' => 'OBONK SOLO', 'currency_id' => [12, 'IDR']],
        3 => ['id' => 3, 'name' => 'OBONK BALI', 'currency_id' => [12, 'IDR']],
        12 => ['id' => 12, 'name' => 'BEBEK H.SLAMET KARTINI', 'currency_id' => [12, 'IDR']],
    ];
    $this->odoo->records['uom.uom'] = [
        1 => ['id' => 1, 'name' => 'Units'],
        13 => ['id' => 13, 'name' => 'L'],
        16 => ['id' => 16, 'name' => 'kg'],
    ];
    config(['odoo.driver' => 'json2', 'odoo.url' => 'https://odoo-uji.test', 'odoo.database' => 'uji', 'odoo.admin_api_key' => 'kunci-uji']);
    $this->app->instance('odoo.admin', $this->odoo);
    $this->folder = base_path('tests/Fixtures/impor-odoo20');
});

function import($test, bool $write = true)
{
    return $test->artisan('odoo:impor-data-induk', ['folder' => $test->folder, '--jalankan' => $write]);
}

/** The record an external id (without the __import__. prefix) points at. */
function imported($test, string $model, string $name): array
{
    $data = collect($test->odoo->records['ir.model.data'] ?? [])->firstWhere('name', $name);
    expect($data)->not->toBeNull("no external id {$name}")->and($data['model'])->toBe($model);

    return $test->odoo->records[$model][$data['res_id']];
}

function loads($test): array
{
    return array_values(array_filter($test->odoo->calls, fn ($c) => str_starts_with($c, 'load ')));
}

it('only shows what it would do without --jalankan', function () {
    import($this, false)
        ->expectsOutputToContain('Uji kering')
        ->expectsOutputToContain('https://odoo-uji.test')
        ->assertSuccessful();

    expect(loads($this))->toBe([]);
});

it('writes units, categories, products, costs, suppliers, and prices in that order', function () {
    import($this)->assertSuccessful();

    expect(loads($this))->toBe([
        'load uom.uom',
        'load product.category',
        'load product.category',
        'load product.template',
        'load product.template',
        'load product.template',
        'load res.partner',
        'load product.supplierinfo',
    ]);
});

it('creates the missing units and reuses the ones Odoo has', function () {
    import($this)->assertSuccessful();

    expect(imported($this, 'uom.uom', 'koki12_satuan_pcs')['name'])->toBe('pcs')
        ->and(imported($this, 'uom.uom', 'koki12_satuan_porsi')['name'])->toBe('porsi')
        ->and(collect($this->odoo->records['uom.uom'])->where('name', 'kg'))->toHaveCount(1);
});

it('puts categories under Bahan', function () {
    import($this)->assertSuccessful();

    $bahan = imported($this, 'product.category', 'koki12_kategori_bahan');
    expect(imported($this, 'product.category', 'koki12_kategori_daging')['parent_id'])->toBe($bahan['id']);
});

it('creates stocked, purchasable products in the new unit and category', function () {
    import($this)->assertSuccessful();

    $kentang = imported($this, 'product.template', 'koki12_produk_104');
    expect($kentang)->toMatchArray([
        'name' => 'KENTANG GORENG PACK 2.5 KG',
        'type' => 'consu',
        'is_storable' => '1',
        'purchase_ok' => '1',
        'sale_ok' => '0',
        'uom_id' => 16,
        'categ_id' => imported($this, 'product.category', 'koki12_kategori_groceries-kitchen')['id'],
    ])->and(imported($this, 'product.template', 'koki12_produk_101')['uom_id'])
        ->toBe(imported($this, 'uom.uom', 'koki12_satuan_pcs')['id']);
});

it('converts each outlet\'s cost to the new unit and skips empty ones', function () {
    import($this)->assertSuccessful();

    // 95.000 per pack of 2,5 kg = 38.000 per kg; 17.000 per 340 ml bottle = 50.000 per litre.
    expect(imported($this, 'product.template', 'koki12_produk_104')['standard_price'])->toBe(FakeOdooGateway::perCompany([2 => '38000']))
        ->and(imported($this, 'product.template', 'koki12_produk_103')['standard_price'])->toBe(FakeOdooGateway::perCompany([2 => '50000']))
        ->and(imported($this, 'product.template', 'koki12_produk_101')['standard_price'])->toBe(FakeOdooGateway::perCompany([2 => '45000', 3 => '47000']))
        ->and(imported($this, 'product.template', 'koki12_produk_102'))->not->toHaveKey('standard_price');
});

it('writes costs one company at a time, in that company', function () {
    import($this)->assertSuccessful();

    $costContexts = collect($this->odoo->calls)->zip($this->odoo->contexts)
        ->filter(fn ($p) => $p[0] === 'load product.template')->map(fn ($p) => $p[1]['allowed_company_ids'] ?? null)->filter()->values();
    expect($costContexts->all())->toBe([[2], [3]]);
});

it('shares merged suppliers and keeps a one-outlet supplier to that outlet\'s company', function () {
    import($this)->assertSuccessful();

    expect(imported($this, 'res.partner', 'koki12_supplier_sumberpangan'))->toMatchArray([
        'name' => 'CV Sumber Pangan', 'is_company' => '1', 'supplier_rank' => '1', 'phone' => '0271-555000', 'city' => 'Solo', 'company_id' => false,
    ])->and(imported($this, 'res.partner', 'koki12_supplier_sayursegar')['company_id'])->toBe(2);
});

it('converts supplier prices and minimum quantities to the new unit', function () {
    import($this)->assertSuccessful();

    expect(imported($this, 'product.supplierinfo', 'koki12_harga_501'))->toMatchArray([
        'partner_id' => imported($this, 'res.partner', 'koki12_supplier_sumberpangan')['id'],
        'product_tmpl_id' => imported($this, 'product.template', 'koki12_produk_104')['id'],
        'price' => '38000', 'min_qty' => '2.5', 'delay' => '1', 'company_id' => false,
    ])->and(imported($this, 'product.supplierinfo', 'koki12_harga_502'))->toMatchArray([
        'price' => '50000', 'min_qty' => '0.68', 'company_id' => 2,
    ]);
});

it('updates instead of duplicating when run again, and never changes the unit of an existing product', function () {
    import($this)->assertSuccessful();
    $counts = collect(['uom.uom', 'product.category', 'product.template', 'res.partner', 'product.supplierinfo'])
        ->mapWithKeys(fn ($m) => [$m => count($this->odoo->records[$m])]);
    // Someone changed the unit in Odoo after stock moved; the import must leave it.
    $id = imported($this, 'product.template', 'koki12_produk_104')['id'];
    $this->odoo->records['product.template'][$id]['uom_id'] = 99;

    import($this)->assertSuccessful();

    expect(collect($counts)->map(fn ($n, $m) => count($this->odoo->records[$m]))->all())->toBe($counts->all())
        ->and($this->odoo->records['product.template'][$id]['uom_id'])->toBe(99);
});

it('stops before writing when an Odoo 12 company has no Odoo 20 match', function () {
    // OBONK BALI has a cost for PICANHA; a company with only empty costs (BEBEK H.SLAMET KARTINI) would not matter.
    unset($this->odoo->records['res.company'][3]);

    import($this)->expectsOutputToContain('Perusahaan "OBONK BALI" belum ada di Odoo 20')->assertFailed();

    expect(loads($this))->toBe([]);
});

it('stops before writing when a unit is neither in Odoo nor to be created', function () {
    unset($this->odoo->records['uom.uom'][13]);

    import($this)->expectsOutputToContain('Satuan "L"')->assertFailed();

    expect(loads($this))->toBe([]);
});

it('stops when Odoo refuses a batch', function () {
    $this->odoo->loadError = 'Kategori wajib diisi';

    import($this)->expectsOutputToContain('Kategori wajib diisi')->assertFailed();
});

it('needs the Odoo admin API key to write', function () {
    config(['odoo.admin_api_key' => null]);

    import($this)->expectsOutputToContain('ODOO_ADMIN_API_KEY')->assertFailed();

    expect(loads($this))->toBe([]);
});

it('dry-runs with the integration user, who may not read external ids', function () {
    config(['odoo.admin_api_key' => null]);
    $this->odoo->denied = ['ir.model.data'];
    $this->app->instance(OdooGateway::class, $this->odoo);

    import($this, false)
        ->expectsOutputToContain('user integrasi (baca saja)')
        ->expectsOutputToContain('tidak boleh membaca external ID')
        ->assertSuccessful();
});

it('refuses to write into the in-memory fake Odoo', function () {
    config(['odoo.driver' => 'fake']);

    import($this)->expectsOutputToContain('ODOO_DRIVER masih "fake"')->assertFailed();
});

it('reads back what it wrote', function () {
    import($this)
        ->expectsOutputToContain('Cek ulang')
        ->expectsOutputToContain('product.template: 4 dari 4')
        ->assertSuccessful();
});
