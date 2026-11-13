<?php

use App\Odoo\Json2OdooGateway;
use App\Odoo\OdooException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function json2(array $overrides = []): Json2OdooGateway
{
    return new Json2OdooGateway([
        'url' => 'https://odoo.test/',
        'database' => 'koki_staging',
        'api_key' => 'secret-key',
        'timeout' => 5,
        ...$overrides,
    ]);
}

it('calls /json/2/<model>/<method> with a bearer key, database header, and named parameters', function () {
    Http::fake(['odoo.test/json/2/*' => Http::response([['id' => 7, 'name' => 'SP/00007']])]);

    $rows = json2()->searchRead('stock.scrap', [['origin', '=', 'APP:abc']], ['id', 'name'], 1);

    expect($rows)->toBe([['id' => 7, 'name' => 'SP/00007']]);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://odoo.test/json/2/stock.scrap/search_read'
        && $r->method() === 'POST'
        && $r->header('Authorization')[0] === 'bearer secret-key'
        && $r->header('X-Odoo-Database')[0] === 'koki_staging'
        && str_starts_with($r->header('User-Agent')[0], 'KOKI-Resto')
        && $r->data() === ['domain' => [['origin', '=', 'APP:abc']], 'fields' => ['id', 'name'], 'limit' => 1]);
});

it('creates one record and returns its id', function () {
    Http::fake(['odoo.test/json/2/stock.scrap/create' => Http::response([42])]);

    expect(json2()->create('stock.scrap', ['product_id' => 5, 'scrap_qty' => 1.5]))->toBe(42);
    Http::assertSent(fn (Request $r) => $r->data() === ['vals_list' => [['product_id' => 5, 'scrap_qty' => 1.5]]]);
});

it('sends record ids for methods on records', function () {
    Http::fake(['odoo.test/json/2/stock.scrap/action_validate' => Http::response('true', 200, ['Content-Type' => 'application/json'])]);

    expect(json2()->call('stock.scrap', 'action_validate', [42]))->toBeTrue();
    Http::assertSent(fn (Request $r) => $r->data() === ['ids' => [42]]);
});

it('omits ids for model-level methods', function () {
    Http::fake(['odoo.test/json/2/*' => Http::response([])]);

    json2()->call('res.partner', 'name_search', [], ['name' => 'Sumber']);

    Http::assertSent(fn (Request $r) => $r->data() === ['name' => 'Sumber']);
});

it('turns an Odoo error into an OdooException with Odoo\'s message', function () {
    Http::fake(['odoo.test/json/2/*' => Http::response([
        'name' => 'odoo.exceptions.UserError',
        'message' => 'You can only scrap products that are in stock',
        'arguments' => ['You can only scrap products that are in stock'],
    ], 422)]);

    json2()->call('stock.scrap', 'action_validate', [42]);
})->throws(OdooException::class, 'Odoo 422 on stock.scrap.action_validate: You can only scrap products that are in stock');

it('reports a rejected API key clearly', function () {
    Http::fake(['odoo.test/json/2/*' => Http::response(['name' => 'werkzeug.exceptions.Unauthorized', 'message' => 'Invalid apikey'], 401)]);

    json2()->searchRead('res.partner', []);
})->throws(OdooException::class, 'Odoo 401 on res.partner.search_read: Invalid apikey');

it('refuses to run without url, database, and API key', function () {
    json2(['api_key' => null]);
})->throws(OdooException::class, 'ODOO_URL, ODOO_DATABASE, and ODOO_API_KEY');
