<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Jobs\SyncMenuForTenant;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Ordering\DecideGuestOrder;
use App\Submissions\SubmissionStatus;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// The outlet's manager (staff role lead) keeps the tables and seats from a staff phone or tablet: the change goes to
// the floor plan of the Odoo restaurant cashier, then the app copies the tables (and gives a new table its QR).

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['restaurant.floor'] = [2 => ['id' => 2, 'name' => 'Lantai 1']];
    $this->odoo->records['restaurant.table'] = [6 => ['id' => 6, 'floor_id' => [2, 'Lantai 1'], 'table_number' => 5, 'seats' => 4, 'active' => true]];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['odoo_pos_config_id' => 1, 'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->table = makeDiningTable($this->t, ['number' => 5, 'seats' => 4, 'odoo_table_id' => 6, 'odoo_floor_id' => 2, 'floor_name' => 'Lantai 1']);
    $this->manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    [, $this->token] = makeDevice($this->t);
    $this->as = function ($staff, string $pin) {
        $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $staff->id, 'pin' => $pin]);

        return $this->withCookie(config('staff.device_cookie'), $this->token);
    };
});

function tableChange(): Submission
{
    return Submission::withoutTenancy()->where('type', 'table_change')->latest('created_at')->firstOrFail();
}

function pushTableChange(): Submission
{
    $change = tableChange();
    app()->call([new PushSubmissionToOdoo($change->id), 'handle']);

    return $change->fresh();
}

it('shows the tables and seats to the outlet manager only', function () {
    ($this->as)($this->manager, '9090')->get('/staf/kelola/meja')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/KelolaMeja')
            ->where('tables', [['id' => $this->table->id, 'number' => 5, 'seats' => 4, 'floor' => 'Lantai 1']])
            ->where('totals', ['tables' => 1, 'seats' => 4])
            ->where('nextNumber', 6)
            ->where('ready', true));
    ($this->as)($this->manager, '9090')->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('canManage', true));

    ($this->as)($this->waiter, '1357')->get('/staf/kelola/meja')->assertForbidden();
    ($this->as)($this->waiter, '1357')->post('/staf/kelola/meja', ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2])->assertForbidden();
    ($this->as)($this->waiter, '1357')->get('/staf/beranda')->assertInertia(fn ($page) => $page->where('canManage', false));
});

it('adds a table to the Odoo floor plan once, then copies the tables again', function () {
    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2])
        ->assertSessionHas('notice', 'Meja 11 (2 kursi) dikirim ke kasir. Kartu QR-nya muncul setelah tersalin.');

    $change = tableChange();
    expect($change->status)->toBe(SubmissionStatus::Pending)
        ->and($change->staff_member_id)->toBe($this->manager->id)
        ->and($change->payload)->toMatchArray(['action' => 'add', 'number' => 11, 'seats' => 2, 'odoo_floor_id' => 2]);
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $change->id);

    expect(pushTableChange()->status)->toBe(SubmissionStatus::Sent)
        ->and(collect($this->odoo->records['restaurant.table'])->firstWhere('table_number', 11))
        ->toMatchArray(['floor_id' => 2, 'seats' => 2])
        ->and(end($this->odoo->contexts))->toMatchArray(['allowed_company_ids' => [34]]);
    Queue::assertPushed(SyncMenuForTenant::class, fn ($job) => $job->tenantId === $this->t['tenant']->id);

    // A retry finds the table by its number on the floor instead of adding another.
    $change->forceFill(['status' => SubmissionStatus::Failed])->save();
    pushTableChange();
    expect(collect($this->odoo->records['restaurant.table'])->where('table_number', 11))->toHaveCount(1);
});

it('brings back an archived table with the same number instead of adding another', function () {
    $this->odoo->records['restaurant.table'][9] = ['id' => 9, 'floor_id' => [2, 'Lantai 1'], 'table_number' => 11, 'seats' => 6, 'active' => false];

    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2]);
    pushTableChange();

    expect($this->odoo->records['restaurant.table'])->toHaveCount(2)
        ->and($this->odoo->records['restaurant.table'][9])->toMatchArray(['seats' => 2, 'active' => true]);
});

it('changes the seats and the number of a table', function () {
    ($this->as)($this->manager, '9090')->put("/staf/kelola/meja/{$this->table->id}", ['client_ref' => (string) Str::uuid(), 'number' => 7, 'seats' => 6])
        ->assertSessionHas('notice', 'Meja 5 menjadi Meja 7, 6 kursi. Dikirim ke kasir.');
    pushTableChange();

    expect($this->odoo->records['restaurant.table'][6])->toMatchArray(['table_number' => 7, 'seats' => 6]);
});

it('checks the number and seats', function (array $data, string $field) {
    makeDiningTable($this->t, ['number' => 8, 'odoo_table_id' => 8, 'odoo_floor_id' => 2]);

    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2, ...$data])
        ->assertSessionHasErrors($field);
    expect(Submission::withoutTenancy()->count())->toBe(0);
})->with([
    'number in use' => [['number' => 8], 'number'],
    'no seats' => [['seats' => 0], 'seats'],
    'too many seats' => [['seats' => 51], 'seats'],
    'no number' => [['number' => null], 'number'],
]);

it('refuses a number another pending change already takes', function () {
    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2]);

    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 4])
        ->assertSessionHasErrors('number');
});

it('records a change sent twice from the same form once', function () {
    $ref = (string) Str::uuid();
    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => $ref, 'number' => 11, 'seats' => 2]);
    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => $ref, 'number' => 11, 'seats' => 2])
        ->assertSessionHas('notice', 'Perubahan ini sudah tercatat.');

    expect(Submission::withoutTenancy()->count())->toBe(1);
});

it('takes a table out of the floor plan', function () {
    ($this->as)($this->manager, '9090')->post("/staf/kelola/meja/{$this->table->id}/nonaktif", ['client_ref' => (string) Str::uuid()])
        ->assertSessionHas('notice', 'Meja 5 dikeluarkan dari denah kasir.');
    pushTableChange();

    expect($this->odoo->records['restaurant.table'][6]['active'])->toBeFalse();
});

it('keeps a table whose order today is not on the bill yet', function () {
    $order = makeGuestOrder($this->t, $this->table, [['item_id' => makeMenuItem($this->t, ['options' => []])->id, 'qty' => 1]]);
    $close = fn () => ($this->as)($this->manager, '9090')->post("/staf/kelola/meja/{$this->table->id}/nonaktif", ['client_ref' => (string) Str::uuid()]);

    $close()->assertSessionHasErrors(['table' => 'Meja 5 masih punya pesanan yang belum masuk tagihan. Selesaikan dulu.']);

    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => app(DecideGuestOrder::class)->confirm($order, $this->waiter, []));
    $close()->assertSessionHasErrors('table');

    GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->update(['billed_at' => now()]);
    $close()->assertSessionHasNoErrors();
    expect(GuestOrder::withoutTenancy()->count())->toBe(1);
});

it('shows changes on their way to the cashier and those that failed', function () {
    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => (string) Str::uuid(), 'number' => 11, 'seats' => 2]);
    tableChange()->forceFill(['status' => SubmissionStatus::Failed])->save();

    ($this->as)($this->manager, '9090')->get('/staf/kelola/meja')
        ->assertInertia(fn ($page) => $page->has('changes', 1)
            ->where('changes.0.title', 'Meja · tambah Meja 11, 2 kursi')
            ->where('changes.0.status.key', 'bad'));
});

it('prints the QR cards of the outlet\'s tables for the manager', function () {
    ($this->as)($this->manager, '9090')->get('/staf/kelola/meja/cetak')->assertOk()
        ->assertInertia(fn ($page) => $page->component('meja/Cetak')
            ->where('tables.0.label', 'Meja 5')
            ->where('back', ['href' => route('staf.tables.index'), 'label' => 'Kelola meja']));
});

it('needs an outlet with an Odoo restaurant cashier', function () {
    $this->t['outlet']->forceFill(['odoo_pos_config_id' => null])->save();
    DiningTable::withoutTenancy()->delete();

    ($this->as)($this->manager, '9090')->get('/staf/kelola/meja')->assertInertia(fn ($page) => $page->where('ready', false));
    ($this->as)($this->manager, '9090')->post('/staf/kelola/meja', ['client_ref' => (string) Str::uuid(), 'number' => 1, 'seats' => 4])
        ->assertSessionHasErrors('number');
});
