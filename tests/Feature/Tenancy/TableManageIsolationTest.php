<?php

use App\Models\Outlet;
use App\Models\Submission;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Str;

// The manager's table screen reaches only the tables of their device's outlet: another tenant's table, or another
// outlet's of the same tenant, is not found, and nothing is sent to Odoo for it.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->a['outlet']->forceFill(['odoo_pos_config_id' => 1, 'odoo_company_id' => 30])->save();
    makeDiningTable($this->a, ['number' => 1, 'odoo_table_id' => 1, 'odoo_floor_id' => 2]);
    $manager = makeStaff($this->a, '9090', ['name' => 'Budi', 'role' => 'lead']);
    [, $token] = makeDevice($this->a);
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $manager->id, 'pin' => '9090']);
    $this->staff = $this->withCookie(config('staff.device_cookie'), $token);

    $this->b = makeTenant('Resto Lain');
    $this->otherTable = makeDiningTable($this->b, ['number' => 3, 'odoo_table_id' => 3]);
    $bali = app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Obonk Bali']));
    $this->baliTable = app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => makeDiningTable(['tenant' => $this->a['tenant'], 'outlet' => $bali], ['number' => 4, 'odoo_table_id' => 4]));
});

it('does not list or change another tenant\'s or another outlet\'s tables', function () {
    $this->staff->get('/staf/kelola/meja')->assertInertia(fn ($page) => $page->has('tables', 1)->where('tables.0.number', 1));

    foreach ([$this->otherTable, $this->baliTable] as $table) {
        $this->staff->put("/staf/kelola/meja/{$table->id}", ['client_ref' => (string) Str::uuid(), 'number' => 9, 'seats' => 2])->assertNotFound();
        $this->staff->post("/staf/kelola/meja/{$table->id}/nonaktif", ['client_ref' => (string) Str::uuid()])->assertNotFound();
    }
    expect(Submission::withoutTenancy()->count())->toBe(0);
});
