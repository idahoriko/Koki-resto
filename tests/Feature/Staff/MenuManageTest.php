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

// The outlet's manager (staff role lead) keeps the menu from a staff device: a dish can be made unavailable until
// reopened (only in the app); name, description and category changes go to Odoo at once; a new dish, a new price
// and removing a dish wait for back office approval, then reach Odoo and the cashier.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['pos.config'] = [1 => ['id' => 1, 'name' => 'POS OBONK SOLO', 'pricelist_id' => [3, 'Harga Obonk Solo']]];
    $this->odoo->records['product.template'] = [754 => ['id' => 754, 'name' => 'Sirloin Wagyu', 'active' => true]];
    $this->odoo->records['product.pricelist.item'] = [40 => ['id' => 40, 'pricelist_id' => [3, 'Harga Obonk Solo'], 'product_tmpl_id' => [754, 'Sirloin Wagyu'],
        'applied_on' => '1_product', 'compute_price' => 'fixed', 'fixed_price' => 203000.0]];
    $this->odoo->records['product.template.attribute.line'] = [
        11 => ['id' => 11, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_id' => [8, 'Kematangan'], 'value_ids' => [30, 31]],
        12 => ['id' => 12, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_id' => [13, 'Ukuran'], 'value_ids' => [40, 41]],
    ];
    $this->odoo->records['product.template.attribute.value'] = [
        101 => ['id' => 101, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_line_id' => [11, 'Kematangan'], 'product_attribute_value_id' => [30, 'Medium'], 'price_extra' => 0.0, 'sequence' => 1],
        102 => ['id' => 102, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_line_id' => [11, 'Kematangan'], 'product_attribute_value_id' => [31, 'Well Done'], 'price_extra' => 0.0, 'sequence' => 0],
        103 => ['id' => 103, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_line_id' => [12, 'Ukuran'], 'product_attribute_value_id' => [40, 'Small'], 'price_extra' => 0.0],
        104 => ['id' => 104, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_line_id' => [12, 'Ukuran'], 'product_attribute_value_id' => [41, 'Reguler'], 'price_extra' => 23000.0],
    ];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['outlet']->update(['name' => 'Obonk Solo']);
    $this->t['outlet']->forceFill(['qr_ordering' => true, 'pos_tax_included' => false, 'odoo_pos_config_id' => 1, 'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->steaks = makeMenuCategory($this->t, ['name' => 'Steak Wagyu', 'odoo_pos_category_id' => 5, 'sequence' => 1]);
    $this->drinks = makeMenuCategory($this->t, ['name' => 'Juice', 'odoo_pos_category_id' => 6, 'station' => 'bar', 'sequence' => 2]);
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $this->steaks->id, 'odoo_product_id' => 1754, 'odoo_template_id' => 754,
        'name' => 'Sirloin Wagyu', 'price' => 203000, 'display_price' => 203000, 'description' => 'Has luar wagyu.',
        'taxes' => [['id' => 1, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]], 'options' => []]);
    $this->manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    $this->waiter = makeStaff($this->t, '1357', ['name' => 'Rina', 'role' => 'service']);
    [, $this->token] = makeDevice($this->t);
    $this->as = function ($staff, string $pin) {
        $this->withCookie(config('staff.device_cookie'), $this->token)->post('/staf/masuk', ['staff_member_id' => $staff->id, 'pin' => $pin]);

        return $this->withCookie(config('staff.device_cookie'), $this->token);
    };
    $this->boss = fn () => ($this->as)($this->manager, '9090');
    $this->ref = fn () => (string) Str::uuid();
});

function menuChange(): Submission
{
    return Submission::withoutTenancy()->where('type', 'menu_change')->latest('created_at')->firstOrFail();
}

function pushMenuChange(): Submission
{
    $change = menuChange();
    app()->call([new PushSubmissionToOdoo($change->id), 'handle']);

    return $change->fresh();
}

function approveMenuChange(array $t): void
{
    test()->actingAs($t['user'])->post('/persetujuan/'.menuChange()->id.'/setujui')->assertSessionHasNoErrors();
}

it('shows the menu to the outlet manager only', function () {
    ($this->boss)()->get('/staf/kelola/menu')->assertOk()
        ->assertInertia(fn ($page) => $page->component('staf/KelolaMenu')
            ->where('categories.0.name', 'Steak Wagyu')
            ->where('categories.0.items.0', ['id' => $this->sirloin->id, 'name' => 'Sirloin Wagyu', 'description' => 'Has luar wagyu.',
                'category_id' => $this->steaks->id, 'price' => 203000, 'status' => 'ok', 'options' => [], 'option_groups' => [], 'options_known' => true,
                'pending' => null])
            ->where('choices', [['id' => $this->steaks->id, 'name' => 'Steak Wagyu'], ['id' => $this->drinks->id, 'name' => 'Juice']])
            ->where('taxIncluded', false));

    ($this->as)($this->waiter, '1357')->get('/staf/kelola/menu')->assertForbidden();
    ($this->as)($this->waiter, '1357')->post("/staf/kelola/menu/{$this->sirloin->id}/kosong", ['kosong' => true])->assertForbidden();
});

describe('unavailable until reopened', function () {
    it('takes a dish off the guest menu until the manager reopens it', function () {
        ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/kosong", ['kosong' => true])
            ->assertSessionHas('notice', 'Sirloin Wagyu kosong sampai dibuka lagi.');

        $item = MenuItem::withoutTenancy()->find($this->sirloin->id);
        expect($item->unavailable_at)->not->toBeNull()
            ->and($item->unavailable_by)->toBe($this->manager->id)
            ->and($item->isSoldOut())->toBeTrue();
        $this->travel(3)->days();
        expect(MenuItem::withoutTenancy()->find($this->sirloin->id)->isSoldOut())->toBeTrue();

        $table = makeDiningTable($this->t);
        $this->post("/m/{$table->qr_code}/pesan", ['guest' => ['name' => 'Tamu', 'phone' => '081200000001'], 'client_ref' => (string) Str::uuid(), 'lines' => [['item_id' => $this->sirloin->id, 'qty' => 1]]])
            ->assertSessionHasErrors();

        ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/kosong", ['kosong' => false])
            ->assertSessionHas('notice', 'Sirloin Wagyu tersedia lagi.');
        expect(MenuItem::withoutTenancy()->find($this->sirloin->id)->isSoldOut())->toBeFalse();
    });

    it('opens a dish that was sold out for today too', function () {
        $this->sirloin->update(['sold_out_until' => now()->addHours(3)]);

        ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/kosong", ['kosong' => false]);

        expect(MenuItem::withoutTenancy()->find($this->sirloin->id)->isSoldOut())->toBeFalse();
    });

    it('keeps an unavailable dish closed from the service station', function () {
        ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/kosong", ['kosong' => true]);

        ($this->as)($this->waiter, '1357')->get('/staf/pesanan')
            ->assertInertia(fn ($page) => $page->where('menu.0.items.0.unavailable', true)->where('menu.0.items.0.sold_out', true));
        ($this->as)($this->waiter, '1357')->post("/staf/menu/{$this->sirloin->id}/habis", ['sold_out' => false])
            ->assertSessionHas('notice', 'Sirloin Wagyu dikosongkan kepala outlet. Buka lagi dari Kelola menu.');
        expect(MenuItem::withoutTenancy()->find($this->sirloin->id)->isSoldOut())->toBeTrue();
    });
});

describe('changes sent at once', function () {
    it('renames, redescribes and moves a dish in Odoo without approval', function () {
        ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu MB5',
            'description' => 'Has luar wagyu MB5.', 'menu_category_id' => $this->steaks->id, 'price' => 203000])
            ->assertSessionHas('notice', 'Perubahan Sirloin Wagyu dikirim ke kasir.');

        $change = menuChange();
        expect($change->status)->toBe(SubmissionStatus::Pending);
        Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $change->id);

        expect(pushMenuChange()->status)->toBe(SubmissionStatus::Sent)
            ->and($this->odoo->records['product.template'][754])->toMatchArray([
                'name' => 'Sirloin Wagyu MB5', 'description_sale' => 'Has luar wagyu MB5.', 'public_description' => 'Has luar wagyu MB5.',
            ])
            ->and($this->odoo->records['product.pricelist.item'][40]['fixed_price'])->toBe(203000.0)
            ->and(end($this->odoo->contexts))->toMatchArray(['allowed_company_ids' => [34]]);
        $note = collect($this->odoo->records['mail.message'])->sole();
        expect($note['body'])->toBe("Diubah dari aplikasi KOKI Resto: Sirloin Wagyu: nama Sirloin Wagyu MB5, deskripsi diubah · diminta Budi (APP:{$change->id})");
        Queue::assertPushed(SyncMenuForTenant::class);

        // A retry posts no second note.
        $change->forceFill(['status' => SubmissionStatus::Failed])->save();
        pushMenuChange();
        expect($this->odoo->records['mail.message'])->toHaveCount(1);
    });

    it('moves a dish to another category', function () {
        ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu',
            'description' => 'Has luar wagyu.', 'menu_category_id' => $this->drinks->id, 'price' => 203000]);
        pushMenuChange();

        expect($this->odoo->records['product.template'][754])->toMatchArray(['pos_categ_ids' => [[6, 0, [6]]]])
            ->not->toHaveKey('description_sale');
    });

    it('says when nothing changed', function () {
        ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu',
            'description' => 'Has luar wagyu.', 'menu_category_id' => $this->steaks->id, 'price' => 203000])
            ->assertSessionHas('notice', 'Sirloin Wagyu tidak berubah.');
        expect(Submission::withoutTenancy()->count())->toBe(0);
    });
});

describe('changes back office approves first', function () {
    it('holds a new price until back office approves, then writes the cashier pricelist', function () {
        ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu',
            'description' => 'Has luar wagyu.', 'menu_category_id' => $this->steaks->id, 'price' => 210000])
            ->assertSessionHas('notice', 'Harga baru Sirloin Wagyu menunggu persetujuan back office.');

        expect(menuChange()->status)->toBe(SubmissionStatus::Held);
        Queue::assertNotPushed(PushSubmissionToOdoo::class);
        ($this->boss)()->get('/staf/kelola/menu')->assertInertia(fn ($page) => $page->where('categories.0.items.0.pending', 'Menunggu persetujuan back office'));

        $this->actingAs($this->t['user'])->get('/persetujuan')
            ->assertInertia(fn ($page) => $page->where('items.0.type_label', 'Menu')
                ->where('items.0.title', 'Harga Sirloin Wagyu')
                ->where('items.0.facts', [['Harga di menu', 'Rp 203.000 → Rp 210.000'], ['Harga tampil', 'sebelum pajak'], ['Diminta', 'Budi']]));

        approveMenuChange($this->t);
        pushMenuChange();
        expect($this->odoo->records['product.pricelist.item'][40]['fixed_price'])->toBe(210000.0)
            ->and(collect($this->odoo->records['mail.message'])->sole()['body'])->toContain('disetujui '.$this->t['user']->name);
    });

    it('works out the price before tax when the outlet shows prices with tax', function () {
        $this->t['outlet']->forceFill(['pos_tax_included' => true])->save();
        $this->sirloin->update(['display_price' => 223300]);

        ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin Wagyu',
            'description' => 'Has luar wagyu.', 'menu_category_id' => $this->steaks->id, 'price' => 231000]);

        expect(menuChange()->payload['values'])->toMatchArray(['price' => 210000, 'display_price' => 231000]);
    });

    it('adds a new dish with the choices of another, once', function () {
        ($this->boss)()->post('/staf/kelola/menu', ['client_ref' => ($this->ref)(), 'name' => 'Striploin Wagyu', 'description' => 'Wagyu bagian striploin.',
            'menu_category_id' => $this->steaks->id, 'price' => 215000, 'like_item_id' => $this->sirloin->id])
            ->assertSessionHas('notice', 'Menu baru Striploin Wagyu menunggu persetujuan back office.');
        expect(menuChange()->status)->toBe(SubmissionStatus::Held);

        approveMenuChange($this->t);
        $change = pushMenuChange();

        $new = collect($this->odoo->records['product.template'])->firstWhere('name', 'Striploin Wagyu');
        expect($new)->toMatchArray(['type' => 'consu', 'available_in_pos' => true, 'sale_ok' => true, 'list_price' => 215000,
            'pos_categ_ids' => [[6, 0, [5]]], 'taxes_id' => [[6, 0, [1]]], 'description_sale' => 'Wagyu bagian striploin.'])
            ->and($new['description'])->toContain("APP:{$change->id}")
            ->and($new['attribute_line_ids'])->toBe([[0, 0, ['attribute_id' => 8, 'value_ids' => [[6, 0, [30, 31]]]]], [0, 0, ['attribute_id' => 13, 'value_ids' => [[6, 0, [40, 41]]]]]]);
        // The Reguler size costs the same extra as on the dish it was copied from, and the choices keep its order.
        $values = collect($this->odoo->records['product.template.attribute.value'])->where('product_tmpl_id', $new['id'])->keyBy('product_attribute_value_id');
        expect($values[41]['price_extra'])->toBe(23000.0)
            ->and([$values[30]['sequence'], $values[31]['sequence']])->toBe([1, 0])
            ->and(collect($this->odoo->records['product.pricelist.item'])->firstWhere('product_tmpl_id', $new['id']))->toMatchArray(['fixed_price' => 215000, 'applied_on' => '1_product']);

        $change->forceFill(['status' => SubmissionStatus::Failed])->save();
        pushMenuChange();
        expect(collect($this->odoo->records['product.template'])->where('name', 'Striploin Wagyu'))->toHaveCount(1)
            ->and(collect($this->odoo->records['product.pricelist.item'])->where('product_tmpl_id', $new['id']))->toHaveCount(1);
    });

    it('gives a new dish the product taxes, not the ones the cashier swaps them for', function () {
        // The cashier's fiscal position (e.g. "Tanpa PB1") swaps PB1 for a 0% tax at the till only.
        $this->sirloin->forceFill(['taxes' => [['id' => 9, 'name' => 'PB1 dibebaskan 0%', 'amount' => 0, 'included' => false]],
            'product_taxes' => [['id' => 1, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]]])->save();

        ($this->boss)()->post('/staf/kelola/menu', ['client_ref' => ($this->ref)(), 'name' => 'Striploin Wagyu', 'description' => null,
            'menu_category_id' => $this->steaks->id, 'price' => 215000, 'like_item_id' => $this->sirloin->id]);

        expect(menuChange()->payload['values'])->toMatchArray(['tax_ids' => [1], 'price' => 215000]);
    });

    it('removes a dish by archiving it in Odoo once approved', function () {
        ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/hapus", ['client_ref' => ($this->ref)()])
            ->assertSessionHas('notice', 'Hapus Sirloin Wagyu menunggu persetujuan back office.');

        approveMenuChange($this->t);
        pushMenuChange();

        expect($this->odoo->records['product.template'][754]['active'])->toBeFalse();
    });

    it('shows the manager why back office refused', function () {
        ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/hapus", ['client_ref' => ($this->ref)()]);
        $this->actingAs($this->t['user'])->post('/persetujuan/'.menuChange()->id.'/tolak', ['note' => 'Masih laku']);

        ($this->boss)()->get('/staf/kelola/menu')
            ->assertInertia(fn ($page) => $page->where('categories.0.items.0.pending', null)
                ->where('changes.0.status.label', 'Ditolak: Masih laku'));
    });

    it('waits for one decision per dish', function () {
        ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/hapus", ['client_ref' => ($this->ref)()]);

        ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ['client_ref' => ($this->ref)(), 'name' => 'Sirloin', 'description' => null,
            'menu_category_id' => $this->steaks->id, 'price' => 203000])
            ->assertSessionHasErrors(['menu' => 'Sirloin Wagyu masih menunggu persetujuan back office.']);
    });
});

it('checks what the manager types', function (array $data, string $field) {
    ($this->boss)()->post('/staf/kelola/menu', ['client_ref' => ($this->ref)(), 'name' => 'Striploin', 'menu_category_id' => $this->steaks->id, 'price' => 215000, ...$data])
        ->assertSessionHasErrors($field);
    expect(Submission::withoutTenancy()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'a name in use' => [['name' => 'sirloin wagyu'], 'name'],
    'no price' => [['price' => 0], 'price'],
    'too dear' => [['price' => 10000001], 'price'],
    'cents' => [['price' => 215000.5], 'price'],
    'unknown category' => [['menu_category_id' => 999], 'menu_category_id'],
    'unknown dish to copy' => [['like_item_id' => 999], 'like_item_id'],
]);

it('records a form sent twice once', function () {
    $ref = ($this->ref)();
    ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/hapus", ['client_ref' => $ref]);
    ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/hapus", ['client_ref' => $ref])->assertSessionHas('notice', 'Perubahan ini sudah tercatat.');

    expect(Submission::withoutTenancy()->count())->toBe(1);
});

it('lets only back office approve menu changes', function () {
    ($this->boss)()->post("/staf/kelola/menu/{$this->sirloin->id}/hapus", ['client_ref' => ($this->ref)()]);
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);

    $this->actingAs($viewer)->post('/persetujuan/'.menuChange()->id.'/setujui')->assertForbidden();
});
