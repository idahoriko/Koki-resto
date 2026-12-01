<?php

use App\Odoo\Legacy\Odoo12Reader;
use App\Odoo\OdooException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

function odoo12(): Odoo12Reader
{
    return new Odoo12Reader([
        'url' => 'https://odoo12.test',
        'database' => 'obonk',
        'username' => 'analis',
        'password' => 'rahasia',
        'timeout' => 5,
    ]);
}

/** Fake Odoo 12 /jsonrpc: login returns uid 12, execute_kw answers from $answers keyed by "model.method". */
function fakeOdoo12(array $answers = []): void
{
    Http::fake(['odoo12.test/jsonrpc' => function (Request $request) use ($answers) {
        $p = $request->data()['params'];
        if ($p['service'] === 'common') {
            return Http::response(['jsonrpc' => '2.0', 'result' => 12]);
        }
        [, , , $model, $method] = $p['args'];
        $key = "{$model}.{$method}";
        if (! array_key_exists($key, $answers)) {
            return Http::response(['jsonrpc' => '2.0', 'error' => ['data' => ['message' => "Object {$model} doesn't exist"]]]);
        }

        return Http::response(['jsonrpc' => '2.0', 'result' => $answers[$key]]);
    }]);
}

it('logs in with user and password and reads with execute_kw', function () {
    fakeOdoo12(['uom.uom.search_read' => [['id' => 1, 'name' => 'kg']]]);

    expect(odoo12()->searchRead('uom.uom', [], ['name']))->toBe([['id' => 1, 'name' => 'kg']]);

    Http::assertSent(fn (Request $r) => $r->data()['params']['service'] === 'common'
        && $r->data()['params']['args'] === ['obonk', 'analis', 'rahasia']);
    Http::assertSent(fn (Request $r) => $r->data()['params']['service'] === 'object'
        && array_slice($r->data()['params']['args'], 0, 5) === ['obonk', 12, 'rahasia', 'uom.uom', 'search_read']);
});

it('refuses any method that is not a read', function () {
    fakeOdoo12();

    odoo12()->execute('product.product', 'write', [[1], ['name' => 'x']]);
})->throws(OdooException::class, 'hanya-baca');

it('pages through large tables', function () {
    Http::fake(['odoo12.test/jsonrpc' => Http::sequence()
        ->push(['jsonrpc' => '2.0', 'result' => 12])
        ->push(['jsonrpc' => '2.0', 'result' => [['id' => 1], ['id' => 2]]])
        ->push(['jsonrpc' => '2.0', 'result' => [['id' => 3]]]),
    ]);

    $rows = iterator_to_array(odoo12()->each('product.product', [], ['id'], batch: 2), false);

    expect(array_column($rows, 'id'))->toBe([1, 2, 3]);
});

it('only asks for fields that exist on the model', function () {
    fakeOdoo12(['product.product.fields_get' => ['name' => ['type' => 'char'], 'uom_id' => ['type' => 'many2one']]]);

    expect(odoo12()->availableFields('product.product', ['name', 'uom_id', 'tidak_ada']))->toBe(['name', 'uom_id']);
});

it('stops with a clear message when the login is rejected', function () {
    Http::fake(['odoo12.test/jsonrpc' => Http::response(['jsonrpc' => '2.0', 'result' => false])]);

    odoo12()->searchRead('uom.uom', []);
})->throws(OdooException::class, 'Login Odoo 12 gagal');

it('exports master data to CSV files and skips modules that are not installed', function () {
    fakeOdoo12([
        'uom.uom.fields_get' => ['name' => [], 'category_id' => []],
        'uom.uom.search_read' => [['id' => 3, 'name' => 'kg', 'category_id' => [2, 'Weight']]],
        'product.product.fields_get' => ['name' => [], 'uom_id' => [], 'standard_price' => []],
        'product.product.search_read' => [['id' => 7, 'name' => 'Tenderloin', 'uom_id' => [3, 'kg'], 'standard_price' => 185000.0]],
    ]);
    $folder = storage_path('framework/testing/odoo12-'.uniqid());
    config(['odoo12.url' => 'https://odoo12.test', 'odoo12.database' => 'obonk', 'odoo12.username' => 'analis', 'odoo12.password' => 'rahasia']);

    $this->artisan('odoo12:ekspor', ['--folder' => $folder])->assertSuccessful();

    expect(file_get_contents("{$folder}/produk.csv"))->toBe("id,name,uom_id,uom_id_nama,standard_price\n7,Tenderloin,3,kg,185000\n")
        ->and(file_get_contents("{$folder}/satuan.csv"))->toContain('3,kg,2,Weight')
        ->and(file_exists("{$folder}/outlet_pos.csv"))->toBeFalse()
        ->and(file_get_contents("{$folder}/RINGKASAN.md"))->toContain('Dilewati')->toContain('pos.config');

    File::deleteDirectory($folder);
});

it('exports only the datasets asked for, such as the cashier menu and its prices', function () {
    fakeOdoo12([
        'product.product.fields_get' => ['name' => [], 'pos_categ_id' => ['type' => 'many2one'], 'available_in_pos' => ['type' => 'boolean']],
        'product.product.search_read' => [['id' => 9, 'name' => 'SIRLOIN WAGYU ALA BALI', 'pos_categ_id' => [4, 'STEAK WAGYU']]],
        'product.pricelist.item.fields_get' => ['pricelist_id' => ['type' => 'many2one'], 'fixed_price' => []],
        'product.pricelist.item.search_read' => [['id' => 1, 'pricelist_id' => [3, 'SOLO'], 'fixed_price' => 185000.0]],
    ]);
    $folder = storage_path('framework/testing/odoo12-'.uniqid());
    config(['odoo12.url' => 'https://odoo12.test', 'odoo12.database' => 'obonk', 'odoo12.username' => 'analis', 'odoo12.password' => 'rahasia']);

    $this->artisan('odoo12:ekspor', ['--folder' => $folder, '--data' => 'menu_kasir,daftar_harga'])->assertSuccessful();

    expect(file_get_contents("{$folder}/menu_kasir.csv"))->toBe("id,name,pos_categ_id,pos_categ_id_nama\n9,\"SIRLOIN WAGYU ALA BALI\",4,\"STEAK WAGYU\"\n")
        ->and(file_get_contents("{$folder}/daftar_harga.csv"))->toBe("id,pricelist_id,pricelist_id_nama,fixed_price\n1,3,SOLO,185000\n")
        ->and(file_exists("{$folder}/produk.csv"))->toBeFalse()
        ->and(file_exists("{$folder}/hpp_per_perusahaan.csv"))->toBeFalse();

    File::deleteDirectory($folder);
});

it('exports product cost per outlet company with force_company', function () {
    Http::fake(['odoo12.test/jsonrpc' => function (Request $request) {
        $p = $request->data()['params'];
        if ($p['service'] === 'common') {
            return Http::response(['result' => 12]);
        }
        [, , , $model, $method] = $p['args'];
        $kwargs = (array) ($p['args'][6] ?? []); // sent as an object so Odoo gets {} when empty
        $result = match ("{$model}.{$method}") {
            'res.company.search_read' => [
                ['id' => 1, 'name' => 'PT KOKI', 'parent_id' => false],
                ['id' => 24, 'name' => 'OBONK SOLO', 'parent_id' => [1, 'PT KOKI']],
                ['id' => 28, 'name' => 'OBONK JATIWARINGIN', 'parent_id' => [1, 'PT KOKI']],
            ],
            'product.product.search_read' => [['id' => 7, 'name' => 'PICANHA 160 gr',
                'standard_price' => match ($kwargs['context']['force_company'] ?? null) {
                    24 => 28800.0, 28 => 25270.0, default => 0.0
                }]],
            default => null,
        };

        return $result === null
            ? Http::response(['error' => ['data' => ['message' => "Object {$model} doesn't exist"]]])
            : Http::response(['result' => $result]);
    }]);
    $folder = storage_path('framework/testing/odoo12-'.uniqid());
    config(['odoo12.url' => 'https://odoo12.test', 'odoo12.database' => 'obonk', 'odoo12.username' => 'analis', 'odoo12.password' => 'rahasia']);

    $this->artisan('odoo12:ekspor', ['--folder' => $folder])->assertSuccessful();

    expect(file_get_contents("{$folder}/hpp_per_perusahaan.csv"))
        ->toBe("id,name,\"OBONK SOLO\",\"OBONK JATIWARINGIN\"\n7,\"PICANHA 160 gr\",28800,25270\n");

    File::deleteDirectory($folder);
});
