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

// The shared list of choices (Odoo no-variant attributes and their values: doneness, sauce, quick notes) is kept by
// back office on the Pilihan menu page: new groups ("pick one" or "any number"), new values, names and order. The list
// is shared by every outlet and brand; which choices a dish offers is set on the dish.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['product.attribute'] = [
        8 => ['id' => 8, 'name' => 'Kematangan', 'create_variant' => 'no_variant', 'display_type' => 'radio', 'sequence' => 1],
    ];
    $this->odoo->records['product.attribute.value'] = [
        30 => ['id' => 30, 'attribute_id' => [8, 'Kematangan'], 'name' => 'Medium', 'sequence' => 1],
        31 => ['id' => 31, 'attribute_id' => [8, 'Kematangan'], 'name' => 'Well Done', 'sequence' => 2],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['user']->update(['name' => 'Ani']);
    $this->t['outlet']->forceFill(['name' => 'Obonk Solo', 'odoo_pos_config_id' => 1, 'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->doneness = makeOptionGroup($this->t, ['odoo_attribute_id' => 8, 'name' => 'Kematangan', 'sequence' => 1], [30 => 'Medium', 31 => 'Well Done']);
    makeMenuItem($this->t, ['name' => 'Sirloin Wagyu', 'options' => [['attribute_id' => 8, 'name' => 'Kematangan', 'display_type' => 'radio',
        'values' => [['id' => 101, 'attribute_value_id' => 30, 'name' => 'Medium', 'price_extra' => 0, 'display_extra' => 0]]]]]);
    $this->office = fn () => $this->actingAs($this->t['user']);
    $this->ref = fn () => (string) Str::uuid();
});

function optionChange(): Submission
{
    return Submission::withoutTenancy()->where('type', 'option_change')->latest('created_at')->orderByDesc('id')->firstOrFail();
}

function pushOptionChange(): Submission
{
    $change = optionChange();
    app()->call([new PushSubmissionToOdoo($change->id), 'handle']);

    return $change->fresh();
}

it('lists the groups of choices, their values and how many dishes use them', function () {
    makeOptionGroup($this->t, ['odoo_attribute_id' => 20, 'name' => 'Catatan', 'multi' => true, 'sequence' => 4], [60 => 'Saus dipisah']);

    ($this->office)()->get('/menu/pilihan')->assertOk()
        ->assertInertia(fn ($page) => $page->component('menu/Pilihan')
            ->where('canManage', true)
            ->has('groups', 2)
            ->where('groups.0.name', 'Kematangan')
            ->where('groups.0.multi', false)
            ->where('groups.0.dishes', 1)
            ->where('groups.0.values', [['id' => $this->doneness->values[0]->id, 'name' => 'Medium'], ['id' => $this->doneness->values[1]->id, 'name' => 'Well Done']])
            ->where('groups.1.name', 'Catatan')
            ->where('groups.1.multi', true)
            ->where('groups.1.dishes', 0));
});

it('adds a group of quick notes with its values to Odoo, once', function () {
    ($this->office)()->post('/menu/pilihan', ['client_ref' => ($this->ref)(), 'name' => 'Catatan', 'multi' => true, 'values' => "Saus dipisah\nTanpa sayur\n\n"])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', 'Kelompok Catatan dikirim ke Odoo. Sebentar lagi bisa dipasang di menu.');

    $change = optionChange();
    expect($change->status)->toBe(SubmissionStatus::Pending)
        ->and($change->user_id)->toBe($this->t['user']->id)
        ->and($change->outlet_id)->toBe($this->t['outlet']->id)
        ->and($change->payload)->toMatchArray(['action' => 'group_create', 'name' => 'Catatan', 'multi' => true, 'values' => ['Saus dipisah', 'Tanpa sayur']]);
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $change->id);

    expect(pushOptionChange()->status)->toBe(SubmissionStatus::Sent);
    $group = collect($this->odoo->records['product.attribute'])->firstWhere('name', 'Catatan');
    expect($group)->toMatchArray(['create_variant' => 'no_variant', 'display_type' => 'multi'])
        ->and(collect($this->odoo->records['product.attribute.value'])->where('attribute_id', $group['id'])->pluck('name')->all())->toBe(['Saus dipisah', 'Tanpa sayur']);
    Queue::assertPushed(SyncMenuForTenant::class);

    // A retry finds the group and its values by name.
    $change->forceFill(['status' => SubmissionStatus::Failed])->save();
    pushOptionChange();
    expect(collect($this->odoo->records['product.attribute'])->where('name', 'Catatan'))->toHaveCount(1)
        ->and(collect($this->odoo->records['product.attribute.value'])->where('attribute_id', $group['id']))->toHaveCount(2);
});

it('adds a value at the end of a group', function () {
    ($this->office)()->post("/menu/pilihan/{$this->doneness->id}/isi", ['client_ref' => ($this->ref)(), 'name' => 'Rare'])
        ->assertSessionHas('notice', 'Rare ditambahkan ke Kematangan.');
    pushOptionChange();

    expect(collect($this->odoo->records['product.attribute.value'])->firstWhere('name', 'Rare'))->toMatchArray(['attribute_id' => 8, 'sequence' => 3]);
});

it('renames a group or a value for every dish', function () {
    ($this->office)()->put("/menu/pilihan/{$this->doneness->id}", ['client_ref' => ($this->ref)(), 'name' => 'Tingkat kematangan'])
        ->assertSessionHas('notice', 'Kematangan menjadi Tingkat kematangan di semua menu.');
    pushOptionChange();
    expect($this->odoo->records['product.attribute'][8]['name'])->toBe('Tingkat kematangan');

    ($this->office)()->put("/menu/pilihan/isi/{$this->doneness->values[1]->id}", ['client_ref' => ($this->ref)(), 'name' => 'Matang'])
        ->assertSessionHas('notice', 'Well Done menjadi Matang di semua menu.');
    pushOptionChange();
    expect($this->odoo->records['product.attribute.value'][31]['name'])->toBe('Matang');
});

it('puts the values of a group in order', function () {
    [$medium, $wellDone] = $this->doneness->values;

    ($this->office)()->post("/menu/pilihan/{$this->doneness->id}/urutan", ['client_ref' => ($this->ref)(), 'value_ids' => [$wellDone->id, $medium->id]])
        ->assertSessionHas('notice', 'Urutan Kematangan disimpan.');
    pushOptionChange();

    expect($this->odoo->records['product.attribute.value'][31]['sequence'])->toBe(1)
        ->and($this->odoo->records['product.attribute.value'][30]['sequence'])->toBe(2);
});

it('checks names and the order', function (string $uri, array $data, string $field) {
    $uri = str_replace('{group}', (string) $this->doneness->id, $uri);

    ($this->office)()->post($uri, ['client_ref' => ($this->ref)(), ...$data])->assertSessionHasErrors($field);
    expect(Submission::withoutTenancy()->count())->toBe(0);
})->with([
    'group name taken' => ['/menu/pilihan', ['name' => 'kematangan', 'multi' => false, 'values' => 'A'], 'name'],
    'group without values' => ['/menu/pilihan', ['name' => 'Saus', 'multi' => false, 'values' => " \n "], 'values'],
    'no group name' => ['/menu/pilihan', ['name' => '', 'multi' => false, 'values' => 'A'], 'name'],
    'value taken' => ['/menu/pilihan/{group}/isi', ['name' => 'well done'], 'name'],
    'order missing a value' => ['/menu/pilihan/{group}/urutan', ['value_ids' => []], 'value_ids'],
]);

it('refuses a group name another pending change already takes', function () {
    ($this->office)()->post('/menu/pilihan', ['client_ref' => ($this->ref)(), 'name' => 'Catatan', 'multi' => true, 'values' => 'Saus dipisah']);

    ($this->office)()->post('/menu/pilihan', ['client_ref' => ($this->ref)(), 'name' => 'Catatan', 'multi' => true, 'values' => 'Tanpa sayur'])
        ->assertSessionHasErrors('name');
});

it('lets other roles see the list but not change it', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->get('/menu/pilihan')->assertOk()->assertInertia(fn ($page) => $page->where('canManage', false));
    $this->actingAs($viewer)->post('/menu/pilihan', ['client_ref' => ($this->ref)(), 'name' => 'Saus', 'multi' => false, 'values' => 'BBQ'])->assertForbidden();
    $this->actingAs($viewer)->post("/menu/pilihan/{$this->doneness->id}/isi", ['client_ref' => ($this->ref)(), 'name' => 'Rare'])->assertForbidden();
    $this->actingAs($viewer)->put("/menu/pilihan/{$this->doneness->id}", ['client_ref' => ($this->ref)(), 'name' => 'X'])->assertForbidden();
    $this->actingAs($viewer)->put("/menu/pilihan/isi/{$this->doneness->values[0]->id}", ['client_ref' => ($this->ref)(), 'name' => 'X'])->assertForbidden();
    $this->actingAs($viewer)->post("/menu/pilihan/{$this->doneness->id}/urutan", ['client_ref' => ($this->ref)(), 'value_ids' => []])->assertForbidden();

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('is not open to staff devices', function () {
    [, $token] = makeDevice($this->t);

    $this->withCookie(config('staff.device_cookie'), $token)->post('/menu/pilihan', ['client_ref' => ($this->ref)(), 'name' => 'Saus', 'multi' => false, 'values' => 'BBQ'])
        ->assertRedirect('/login');
});
