<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Jobs\SyncMenuForTenant;
use App\Models\MenuItem;
use App\Models\Submission;
use App\Models\User;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Submissions\SubmissionStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// Back office (role back_office or admin) keeps the menu from the Menu page as the outlet manager does from a staff
// screen: unavailable until reopened, name, description, category, price, new dishes and removals. Back office is who
// approves a manager's new price, new dish or removal, so its own changes go to the Odoo cashier at once.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['pos.config'] = [1 => ['id' => 1, 'name' => 'POS OBONK SOLO', 'pricelist_id' => [3, 'Harga Obonk Solo']]];
    $this->odoo->records['product.template'] = [754 => ['id' => 754, 'name' => 'Sirloin Wagyu', 'active' => true]];
    $this->odoo->records['product.pricelist.item'] = [40 => ['id' => 40, 'pricelist_id' => [3, 'Harga Obonk Solo'], 'product_tmpl_id' => [754, 'Sirloin Wagyu'],
        'applied_on' => '1_product', 'compute_price' => 'fixed', 'fixed_price' => 203000.0]];
    $this->odoo->records['product.template.attribute.line'] = [
        11 => ['id' => 11, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_id' => [8, 'Kematangan'], 'value_ids' => [30, 31]],
    ];
    $this->odoo->records['product.template.attribute.value'] = [
        101 => ['id' => 101, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_line_id' => [11, 'Kematangan'], 'product_attribute_value_id' => [30, 'Medium'], 'price_extra' => 0.0, 'sequence' => 1],
        102 => ['id' => 102, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_line_id' => [11, 'Kematangan'], 'product_attribute_value_id' => [31, 'Well Done'], 'price_extra' => 0.0, 'sequence' => 0],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['user']->update(['name' => 'Ani']);
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['qr_ordering' => true, 'pos_tax_included' => false, 'odoo_pos_config_id' => 1, 'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->steaks = makeMenuCategory($this->t, ['name' => 'Steak Wagyu', 'odoo_pos_category_id' => 5, 'sequence' => 1]);
    $this->drinks = makeMenuCategory($this->t, ['name' => 'Juice', 'odoo_pos_category_id' => 6, 'station' => 'bar', 'sequence' => 2]);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $this->steaks->id, 'odoo_product_id' => 1754, 'odoo_template_id' => 754,
        'name' => 'Sirloin Wagyu', 'price' => 203000, 'display_price' => 203000, 'description' => 'Has luar wagyu.',
        'taxes' => [['id' => 1, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]],
        'options' => [['name' => 'Kematangan', 'multi' => false, 'values' => [['id' => 101, 'name' => 'Medium', 'extra' => 0, 'display_extra' => 0]]]]]);
    $this->office = fn () => $this->actingAs($this->t['user']);
    $this->ref = fn () => (string) Str::uuid();
});

function officeMenuChange(): Submission
{
    return Submission::withoutTenancy()->where('type', 'menu_change')->latest('created_at')->firstOrFail();
}

function pushOfficeMenuChange(): Submission
{
    $change = officeMenuChange();
    app()->call([new PushSubmissionToOdoo($change->id), 'handle']);

    return $change->fresh();
}

it('shows what back office can change on the menu page', function () {
    ($this->office)()->get('/menu')->assertOk()
        ->assertInertia(fn ($page) => $page->component('menu/Index')
            ->where('canManage', true)
            ->where('maxPrice', 10_000_000)
            ->where('categories.0.items.0', fn ($item) => collect($item)->only('id', 'name', 'description', 'category_id', 'display_price', 'status', 'pending')->all() === [
                'id' => $this->sirloin->id, 'name' => 'Sirloin Wagyu', 'description' => 'Has luar wagyu.', 'category_id' => $this->steaks->id,
                'display_price' => 203000, 'status' => 'ok', 'pending' => null,
            ])
            ->where('changes', []));
});

it('changes a price at once, without waiting for approval', function () {
    ($this->office)()->put("/menu/item/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu',
        'description' => 'Has luar wagyu.', 'menu_category_id' => $this->steaks->id, 'price' => 210000])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', 'Perubahan Sirloin Wagyu dikirim ke kasir.');

    $change = officeMenuChange();
    expect($change->status)->toBe(SubmissionStatus::Pending)
        ->and($change->user_id)->toBe($this->t['user']->id)
        ->and($change->staff_member_id)->toBeNull()
        ->and($change->payload['requested_by'])->toBe('Ani');
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $change->id);

    expect(pushOfficeMenuChange()->status)->toBe(SubmissionStatus::Sent)
        ->and($this->odoo->records['product.pricelist.item'][40]['fixed_price'])->toBe(210000.0)
        ->and(collect($this->odoo->records['mail.message'])->sole()['body'])
        ->toBe("Diubah dari aplikasi KOKI Resto: Sirloin Wagyu: harga Rp 203.000 → Rp 210.000 · oleh Ani (back office) (APP:{$change->id})");
    Queue::assertPushed(SyncMenuForTenant::class);

    // The outlet manager sees who changed it on the staff screen.
    $manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    [, $token] = makeDevice($this->t);
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $manager->id, 'pin' => '9090']);
    $this->withCookie(config('staff.device_cookie'), $token)->get('/staf/kelola/menu')
        ->assertInertia(fn ($page) => $page->where('changes.0.who', 'Ani')->where('changes.0.title', 'Menu · Sirloin Wagyu: harga Rp 203.000 → Rp 210.000'));
});

it('works out the price before tax when the outlet shows prices with tax', function () {
    $this->t['outlet']->forceFill(['pos_tax_included' => true])->save();
    $this->sirloin->update(['display_price' => 223300]);

    ($this->office)()->put("/menu/item/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu',
        'description' => 'Has luar wagyu.', 'menu_category_id' => $this->steaks->id, 'price' => 231000]);

    expect(officeMenuChange()->payload['values'])->toMatchArray(['price' => 210000, 'display_price' => 231000]);
});

it('adds a new dish with the choices of another at once', function () {
    ($this->office)()->post("/menu/{$this->t['outlet']->id}/baru", ['client_ref' => ($this->ref)(), 'name' => 'Striploin Wagyu',
        'description' => 'Wagyu bagian striploin.', 'menu_category_id' => $this->steaks->id, 'price' => 215000, 'like_item_id' => $this->sirloin->id])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', 'Menu baru Striploin Wagyu dikirim ke kasir.');

    expect(officeMenuChange()->status)->toBe(SubmissionStatus::Pending);
    pushOfficeMenuChange();

    $new = collect($this->odoo->records['product.template'])->firstWhere('name', 'Striploin Wagyu');
    expect($new)->toMatchArray(['available_in_pos' => true, 'list_price' => 215000, 'pos_categ_ids' => [[6, 0, [5]]], 'taxes_id' => [[6, 0, [1]]]])
        ->and($new['attribute_line_ids'])->toBe([[0, 0, ['attribute_id' => 8, 'value_ids' => [[6, 0, [30, 31]]]]]]);
});

it('removes a dish at once', function () {
    ($this->office)()->post("/menu/item/{$this->sirloin->id}/hapus", ['client_ref' => ($this->ref)()])
        ->assertSessionHas('notice', 'Sirloin Wagyu dihapus dari kasir.');

    expect(officeMenuChange()->status)->toBe(SubmissionStatus::Pending);
    pushOfficeMenuChange();
    expect($this->odoo->records['product.template'][754]['active'])->toBeFalse();
});

it('makes a dish unavailable until reopened', function () {
    ($this->office)()->post("/menu/item/{$this->sirloin->id}/kosong", ['kosong' => true])
        ->assertSessionHas('notice', 'Sirloin Wagyu kosong sampai dibuka lagi.');

    $item = MenuItem::withoutTenancy()->find($this->sirloin->id);
    expect($item->isUnavailable())->toBeTrue()->and($item->unavailable_by)->toBeNull();
    ($this->office)()->get('/menu')->assertInertia(fn ($page) => $page->where('categories.0.items.0.status', 'kosong'));

    ($this->office)()->post("/menu/item/{$this->sirloin->id}/kosong", ['kosong' => false])
        ->assertSessionHas('notice', 'Sirloin Wagyu tersedia lagi.');
    expect(MenuItem::withoutTenancy()->find($this->sirloin->id)->isSoldOut())->toBeFalse();
    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('lets an admin change the menu too', function () {
    $admin = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'admin', 'name' => 'Rudi']);

    $this->actingAs($admin)->put("/menu/item/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu',
        'description' => 'Has luar wagyu.', 'menu_category_id' => $this->steaks->id, 'price' => 199000])->assertSessionHasNoErrors();

    expect(officeMenuChange()->user_id)->toBe($admin->id);
});

it('asks back office to decide a manager\'s waiting change first', function () {
    makeSubmission($this->t, ['type' => 'menu_change', 'status' => 'held', 'payload' => ['action' => 'archive', 'menu_item_id' => $this->sirloin->id,
        'odoo_template_id' => 754, 'name' => 'Sirloin Wagyu', 'summary' => 'hapus Sirloin Wagyu', 'requested_by' => 'Budi']]);

    ($this->office)()->get('/menu')->assertInertia(fn ($page) => $page->where('categories.0.items.0.pending', 'Menunggu persetujuan'));
    ($this->office)()->put("/menu/item/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin', 'description' => null,
        'menu_category_id' => $this->steaks->id, 'price' => 203000])
        ->assertSessionHasErrors(['menu' => 'Sirloin Wagyu masih menunggu persetujuan. Putuskan dulu di Persetujuan.']);
});

it('records a resent form once', function () {
    $data = ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu', 'description' => 'Has luar wagyu.', 'menu_category_id' => $this->steaks->id, 'price' => 210000];
    ($this->office)()->put("/menu/item/{$this->sirloin->id}", $data);
    ($this->office)()->put("/menu/item/{$this->sirloin->id}", $data)->assertSessionHas('notice', 'Perubahan ini sudah tercatat.');

    expect(Submission::withoutTenancy()->count())->toBe(1);
});

it('checks what back office types', function (array $data, string $field) {
    ($this->office)()->post("/menu/{$this->t['outlet']->id}/baru", ['client_ref' => ($this->ref)(), 'name' => 'Striploin',
        'menu_category_id' => $this->steaks->id, 'price' => 215000, ...$data])
        ->assertSessionHasErrors($field);
    expect(Submission::withoutTenancy()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'name taken' => [['name' => 'sirloin wagyu'], 'name'],
    'zero price' => [['price' => 0], 'price'],
    'price too high' => [['price' => 10_000_001], 'price'],
    'unknown category' => [['menu_category_id' => 999999], 'menu_category_id'],
]);

it('does not let other roles change the menu', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->post("/menu/{$this->t['outlet']->id}/baru", ['client_ref' => ($this->ref)(), 'name' => 'Baru',
        'menu_category_id' => $this->steaks->id, 'price' => 1000])->assertForbidden();
    $this->actingAs($viewer)->put("/menu/item/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'X',
        'menu_category_id' => $this->steaks->id, 'price' => 1000])->assertForbidden();
    $this->actingAs($viewer)->post("/menu/item/{$this->sirloin->id}/kosong", ['kosong' => true])->assertForbidden();
    $this->actingAs($viewer)->post("/menu/item/{$this->sirloin->id}/hapus", ['client_ref' => ($this->ref)()])->assertForbidden();

    expect(Submission::withoutTenancy()->count())->toBe(0)
        ->and(MenuItem::withoutTenancy()->find($this->sirloin->id)->unavailable_at)->toBeNull();
});
