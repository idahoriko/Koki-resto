<?php

use App\Models\ExpectedReceipt;
use App\Models\Outlet;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Odoo\Sync\SyncExpectedReceipts;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->staffA = makeStaff($this->a, '2468');
    [, $this->tokenA] = makeDevice($this->a);
    $this->foreign = makeExpectedReceipt($this->b);
});

function signInA($test): void
{
    $test->withCookie(config('staff.device_cookie'), $test->tokenA)
        ->post('/staf/masuk', ['staff_member_id' => $test->staffA->id, 'pin' => '2468']);
}

function postReceipt($test, int $id)
{
    return $test->withCookie(config('staff.device_cookie'), $test->tokenA)->post("/staf/terima/{$id}", [
        'client_ref' => 'iso-1',
        'lines' => [['move_id' => 70, 'received' => 5], ['move_id' => 71, 'received' => 10]],
        'photo' => UploadedFile::fake()->image('nota.jpg'),
    ]);
}

it('does not show or accept another tenant\'s delivery', function () {
    signInA($this);

    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->get('/staf/terima')
        ->assertInertia(fn ($page) => $page->has('receipts', 0));
    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->get("/staf/terima/{$this->foreign->id}")
        ->assertRedirect('/staf/terima');
    postReceipt($this, $this->foreign->id)->assertNotFound();

    expect(Submission::withoutTenancy()->count())->toBe(0)
        ->and(ExpectedReceipt::withoutTenancy()->find($this->foreign->id)->submission_id)->toBeNull();
});

it('does not let a device record a delivery for another outlet of the same tenant', function () {
    $other = app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->a['tenant']->id]));
    $elsewhere = makeExpectedReceipt($this->a, ['odoo_picking_id' => 99], $other);
    signInA($this);

    $this->withCookie(config('staff.device_cookie'), $this->tokenA)->get('/staf/terima')
        ->assertInertia(fn ($page) => $page->has('receipts', 0));
    postReceipt($this, $elsewhere->id)->assertNotFound();

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('keeps another tenant\'s copy of the same Odoo receipt when syncing', function () {
    $odoo = new FakeOdooGateway;
    $this->app->instance(OdooGateway::class, $odoo);
    $tenant = app(CurrentTenant::class);
    $tenant->run($this->a['tenant']->id, fn () => $this->a['outlet']->update(['odoo_company_id' => 24]));

    $tenant->run($this->a['tenant']->id, fn () => app(SyncExpectedReceipts::class)->forOutlet($this->a['outlet']->fresh()));

    expect(ExpectedReceipt::withoutTenancy()->find($this->foreign->id))->not->toBeNull();
});
