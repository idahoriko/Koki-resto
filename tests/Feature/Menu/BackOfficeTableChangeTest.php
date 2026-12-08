<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Jobs\SyncMenuForTenant;
use App\Models\Submission;
use App\Models\User;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Submissions\SubmissionStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// Back office (role back_office or admin) keeps each outlet's tables and seats from the Meja & QR page, as the outlet
// manager does from a staff screen: the change goes to the floor plan of the Odoo restaurant cashier at once, then the
// app copies the tables again and gives a new table its QR.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['restaurant.floor'] = [2 => ['id' => 2, 'name' => 'Lantai 1']];
    $this->odoo->records['restaurant.table'] = [6 => ['id' => 6, 'floor_id' => [2, 'Lantai 1'], 'table_number' => 5, 'seats' => 4, 'active' => true]];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['user']->update(['name' => 'Ani']);
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['odoo_pos_config_id' => 1, 'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->table = makeDiningTable($this->t, ['number' => 5, 'seats' => 4, 'odoo_table_id' => 6, 'odoo_floor_id' => 2, 'floor_name' => 'Lantai 1']);
    $this->office = fn () => $this->actingAs($this->t['user']);
});

function officeTableChange(): Submission
{
    return Submission::withoutTenancy()->where('type', 'table_change')->latest('created_at')->firstOrFail();
}

function pushOfficeTableChange(): Submission
{
    $change = officeTableChange();
    app()->call([new PushSubmissionToOdoo($change->id), 'handle']);

    return $change->fresh();
}

it('shows the tables and seats with what back office can change', function () {
    ($this->office)()->get('/meja')->assertOk()
        ->assertInertia(fn ($page) => $page->component('meja/Index')
            ->where('totals', ['tables' => 1, 'seats' => 4])
            ->where('nextNumber', 6)
            ->where('maxSeats', 50)
            ->where('ready', true)
            ->where('changes', []));
});

it('adds a table to the Odoo floor plan at once', function () {
    ($this->office)()->post("/meja/{$this->t['outlet']->id}/tambah", ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', 'Meja 11 (2 kursi) dikirim ke kasir. Kartu QR-nya muncul setelah tersalin.');

    $change = officeTableChange();
    expect($change->status)->toBe(SubmissionStatus::Pending)
        ->and($change->user_id)->toBe($this->t['user']->id)
        ->and($change->staff_member_id)->toBeNull()
        ->and($change->payload)->toMatchArray(['action' => 'add', 'number' => 11, 'seats' => 2, 'odoo_floor_id' => 2, 'requested_by' => 'Ani']);
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $change->id);

    expect(pushOfficeTableChange()->status)->toBe(SubmissionStatus::Sent)
        ->and(collect($this->odoo->records['restaurant.table'])->firstWhere('table_number', 11))->toMatchArray(['floor_id' => 2, 'seats' => 2]);
    Queue::assertPushed(SyncMenuForTenant::class);

    ($this->office)()->get('/meja')->assertInertia(fn ($page) => $page->where('changes.0.title', 'Meja · tambah Meja 11, 2 kursi')
        ->where('changes.0.who', 'Ani'));
});

it('changes the seats and the number of a table', function () {
    ($this->office)()->put("/meja/{$this->table->id}", ['client_ref' => (string) Str::uuid(), 'number' => 7, 'seats' => 6])
        ->assertSessionHas('notice', 'Meja 5 menjadi Meja 7, 6 kursi. Dikirim ke kasir.');
    pushOfficeTableChange();

    expect($this->odoo->records['restaurant.table'][6])->toMatchArray(['table_number' => 7, 'seats' => 6]);
});

it('takes a table out of the floor plan, but not while an order on it is unbilled', function () {
    $order = makeGuestOrder($this->t, $this->table, [['item_id' => makeMenuItem($this->t, ['options' => []])->id, 'qty' => 1]]);
    $close = fn () => ($this->office)()->post("/meja/{$this->table->id}/nonaktif", ['client_ref' => (string) Str::uuid()]);

    $close()->assertSessionHasErrors(['table' => 'Meja 5 masih punya pesanan yang belum masuk tagihan. Selesaikan dulu.']);

    $order->forceFill(['status' => 'rejected'])->save();
    $close()->assertSessionHas('notice', 'Meja 5 dikeluarkan dari denah kasir.');
    pushOfficeTableChange();
    expect($this->odoo->records['restaurant.table'][6]['active'])->toBeFalse();
});

it('checks the number and seats', function (array $data, string $field) {
    ($this->office)()->post("/meja/{$this->t['outlet']->id}/tambah", ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2, ...$data])
        ->assertSessionHasErrors($field);
    expect(Submission::withoutTenancy()->count())->toBe(0);
})->with([
    'number in use' => [['number' => 5], 'number'],
    'no seats' => [['seats' => 0], 'seats'],
    'too many seats' => [['seats' => 51], 'seats'],
]);

it('does not change a table that left the floor plan', function () {
    $this->table->update(['active' => false]);

    ($this->office)()->put("/meja/{$this->table->id}", ['client_ref' => (string) Str::uuid(), 'number' => 5, 'seats' => 6])->assertNotFound();
    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('lets an admin change the tables too', function () {
    $admin = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'admin']);

    $this->actingAs($admin)->put("/meja/{$this->table->id}", ['client_ref' => (string) Str::uuid(), 'number' => 5, 'seats' => 2])->assertSessionHasNoErrors();
    expect(officeTableChange()->user_id)->toBe($admin->id);
});

it('does not let other roles change the tables', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->post("/meja/{$this->t['outlet']->id}/tambah", ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2])->assertForbidden();
    $this->actingAs($viewer)->put("/meja/{$this->table->id}", ['client_ref' => (string) Str::uuid(), 'number' => 5, 'seats' => 2])->assertForbidden();
    $this->actingAs($viewer)->post("/meja/{$this->table->id}/nonaktif", ['client_ref' => (string) Str::uuid()])->assertForbidden();

    expect(Submission::withoutTenancy()->count())->toBe(0);
});
