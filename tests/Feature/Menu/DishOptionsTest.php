<?php

use App\Jobs\PushSubmissionToOdoo;
use App\Models\MenuItem;
use App\Models\OptionGroup;
use App\Models\Submission;
use App\Odoo\FakeOdooGateway;
use App\Odoo\OdooGateway;
use App\Submissions\SubmissionStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// The choices a dish offers (doneness, sauce, size, quick notes) are picked from the shared list, on the dish: the
// outlet manager from Kelola menu, back office from the Menu page. Adding or taking off choices applies at once; a
// new or changed extra price waits for back office approval when the manager asks, like the dish's price. Odoo keeps
// them as the product's attribute lines (no-variant), which the cashier and the bill use.

beforeEach(function () {
    Queue::fake();
    $this->odoo = new FakeOdooGateway;
    $this->odoo->records['pos.config'] = [1 => ['id' => 1, 'name' => 'POS OBONK SOLO', 'pricelist_id' => [3, 'Harga Obonk Solo']]];
    $this->odoo->records['product.template'] = [754 => ['id' => 754, 'name' => 'Sirloin Wagyu', 'active' => true]];
    $this->odoo->records['product.pricelist.item'] = [40 => ['id' => 40, 'pricelist_id' => [3, 'Harga Obonk Solo'], 'product_tmpl_id' => [754, 'Sirloin Wagyu'],
        'applied_on' => '1_product', 'compute_price' => 'fixed', 'fixed_price' => 203000.0]];
    $attribute = fn (int $id, string $name, string $type = 'radio') => ['id' => $id, 'name' => $name, 'create_variant' => 'no_variant', 'display_type' => $type];
    $this->odoo->records['product.attribute'] = [8 => $attribute(8, 'Kematangan'), 9 => $attribute(9, 'Saus'), 13 => $attribute(13, 'Ukuran'), 20 => $attribute(20, 'Catatan', 'multi')];
    $this->odoo->records['product.template.attribute.line'] = [
        11 => ['id' => 11, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_id' => [8, 'Kematangan'], 'value_ids' => [30, 31], 'sequence' => 0],
        12 => ['id' => 12, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_id' => [13, 'Ukuran'], 'value_ids' => [40, 41], 'sequence' => 1],
    ];
    $ptav = fn (int $id, int $line, int $value, float $extra = 0) => ['id' => $id, 'product_tmpl_id' => [754, 'Sirloin Wagyu'], 'attribute_line_id' => [$line, ''],
        'product_attribute_value_id' => [$value, ''], 'price_extra' => $extra, 'ptav_active' => true, 'sequence' => 0];
    $this->odoo->records['product.template.attribute.value'] = [101 => $ptav(101, 11, 30), 102 => $ptav(102, 11, 31), 103 => $ptav(103, 12, 40), 104 => $ptav(104, 12, 41, 23000)];
    $this->app->instance(OdooGateway::class, $this->odoo);

    $this->t = makeTenant();
    $this->t['user']->update(['name' => 'Ani']);
    $this->t['outlet']->forceFill(['name' => 'Obonk Solo', 'pos_tax_included' => false, 'odoo_pos_config_id' => 1, 'odoo_company_id' => 30, 'odoo_pos_company_id' => 34])->save();
    $this->groups = collect([
        makeOptionGroup($this->t, ['odoo_attribute_id' => 8, 'name' => 'Kematangan', 'sequence' => 1], [30 => 'Medium', 31 => 'Well Done']),
        makeOptionGroup($this->t, ['odoo_attribute_id' => 9, 'name' => 'Saus', 'sequence' => 2], [50 => 'Mushroom', 51 => 'BBQ']),
        makeOptionGroup($this->t, ['odoo_attribute_id' => 13, 'name' => 'Ukuran', 'sequence' => 3], [40 => 'Small', 41 => 'Reguler']),
        makeOptionGroup($this->t, ['odoo_attribute_id' => 20, 'name' => 'Catatan', 'multi' => true, 'sequence' => 4], [60 => 'Saus dipisah', 61 => 'Tanpa sayur']),
    ])->keyBy('name');
    $this->steaks = makeMenuCategory($this->t, ['name' => 'Steak Wagyu', 'odoo_pos_category_id' => 5]);
    $value = fn (int $ptav, int $id, string $name, int $extra = 0) => ['id' => $ptav, 'attribute_value_id' => $id, 'name' => $name, 'price_extra' => $extra, 'display_extra' => $extra];
    $this->sirloin = makeMenuItem($this->t, ['menu_category_id' => $this->steaks->id, 'odoo_product_id' => 1754, 'odoo_template_id' => 754,
        'name' => 'Sirloin Wagyu', 'price' => 203000, 'display_price' => 203000, 'description' => 'Has luar wagyu.',
        'taxes' => [['id' => 1, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]],
        'options' => [
            ['attribute_id' => 8, 'name' => 'Kematangan', 'display_type' => 'radio', 'values' => [$value(101, 30, 'Medium'), $value(102, 31, 'Well Done')]],
            ['attribute_id' => 13, 'name' => 'Ukuran', 'display_type' => 'radio', 'values' => [$value(103, 40, 'Small'), $value(104, 41, 'Reguler', 23000)]],
        ]]);
    $this->manager = makeStaff($this->t, '9090', ['name' => 'Budi', 'role' => 'lead']);
    [, $token] = makeDevice($this->t);
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $this->manager->id, 'pin' => '9090']);
    $this->boss = fn () => $this->withCookie(config('staff.device_cookie'), $token);
    $this->office = fn () => $this->actingAs($this->t['user']);

    // ['Kematangan' => ['Medium' => 0], ...] as the form sends it: local ids and the extra price as the menu shows it.
    $this->opts = fn (array $spec) => collect($spec)->map(fn ($values, $group) => [
        'group_id' => $this->groups[$group]->id,
        'values' => collect($values)->map(fn ($extra, $name) => ['value_id' => $this->groups[$group]->values->firstWhere('name', $name)->id, 'extra' => $extra])->values()->all(),
    ])->values()->all();
    $this->form = fn (array $options, array $more = []) => ['client_ref' => (string) Str::uuid(), 'name' => 'Sirloin Wagyu', 'description' => 'Has luar wagyu.',
        'menu_category_id' => $this->steaks->id, 'price' => 203000, 'options' => ($this->opts)($options), ...$more];
    $this->now = ['Kematangan' => ['Medium' => 0, 'Well Done' => 0], 'Ukuran' => ['Small' => 0, 'Reguler' => 23000]];
});

function dishChange(): Submission
{
    return Submission::withoutTenancy()->where('type', 'menu_change')->latest('created_at')->orderByDesc('id')->firstOrFail();
}

function pushDishChange(): Submission
{
    $change = dishChange();
    app()->call([new PushSubmissionToOdoo($change->id), 'handle']);

    return $change->fresh();
}

/** The attribute lines of an Odoo product: attribute id => [value ids], in the order Odoo shows them. */
function odooLines(FakeOdooGateway $odoo, int $template): array
{
    return collect($odoo->records['product.template.attribute.line'])
        ->filter(fn ($l) => (is_array($l['product_tmpl_id']) ? $l['product_tmpl_id'][0] : $l['product_tmpl_id']) === $template)
        ->sortBy('sequence')
        ->mapWithKeys(fn ($l) => [(is_array($l['attribute_id']) ? $l['attribute_id'][0] : $l['attribute_id']) => array_values($l['value_ids'])])
        ->all();
}

/** The extra price of a value on an Odoo product's active choices. */
function odooExtra(FakeOdooGateway $odoo, int $template, int $value): ?float
{
    $ptav = collect($odoo->records['product.template.attribute.value'])->first(fn ($v) => (is_array($v['product_tmpl_id']) ? $v['product_tmpl_id'][0] : $v['product_tmpl_id']) === $template
        && (is_array($v['product_attribute_value_id']) ? $v['product_attribute_value_id'][0] : $v['product_attribute_value_id']) === $value
        && ($v['ptav_active'] ?? true));

    return $ptav ? (float) $ptav['price_extra'] : null;
}

it('shows each dish\'s choices against the shared list', function () {
    $expected = [
        ['group_id' => $this->groups['Kematangan']->id, 'values' => [
            ['value_id' => $this->groups['Kematangan']->values[0]->id, 'extra' => 0], ['value_id' => $this->groups['Kematangan']->values[1]->id, 'extra' => 0]]],
        ['group_id' => $this->groups['Ukuran']->id, 'values' => [
            ['value_id' => $this->groups['Ukuran']->values[0]->id, 'extra' => 0], ['value_id' => $this->groups['Ukuran']->values[1]->id, 'extra' => 23000]]],
    ];

    ($this->office)()->get('/menu')->assertInertia(fn ($page) => $page->has('library', 4)
        ->where('library.3', ['id' => $this->groups['Catatan']->id, 'name' => 'Catatan', 'multi' => true, 'values' => [
            ['id' => $this->groups['Catatan']->values[0]->id, 'name' => 'Saus dipisah'], ['id' => $this->groups['Catatan']->values[1]->id, 'name' => 'Tanpa sayur']]])
        ->where('categories.0.items.0.option_groups', $expected)
        ->where('categories.0.items.0.options_known', true));
    ($this->boss)()->get('/staf/kelola/menu')->assertInertia(fn ($page) => $page->has('library', 4)
        ->where('categories.0.items.0.option_groups', $expected));
});

it('adds a sauce and quick notes to a dish at once for the manager', function () {
    ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ($this->form)([...$this->now,
        'Saus' => ['Mushroom' => 0, 'BBQ' => 0], 'Catatan' => ['Saus dipisah' => 0, 'Tanpa sayur' => 0]]))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', 'Perubahan Sirloin Wagyu dikirim ke kasir.');

    $change = dishChange();
    expect($change->status)->toBe(SubmissionStatus::Pending)
        ->and($change->payload['summary'])->toBe('Sirloin Wagyu: pilihan +Saus (Mushroom, BBQ), +Catatan (Saus dipisah, Tanpa sayur)')
        ->and($change->payload['changes'][0])->toMatchArray(['field' => 'options', 'label' => 'Pilihan']);
    Queue::assertPushed(PushSubmissionToOdoo::class, fn ($job) => $job->submissionId === $change->id);

    expect(pushDishChange()->status)->toBe(SubmissionStatus::Sent)
        // In the order of the shared list: Kematangan, Saus, Ukuran, Catatan.
        ->and(odooLines($this->odoo, 754))->toBe([8 => [30, 31], 9 => [50, 51], 13 => [40, 41], 20 => [60, 61]])
        ->and(odooExtra($this->odoo, 754, 41))->toBe(23000.0)
        ->and(odooExtra($this->odoo, 754, 60))->toBe(0.0);

    // A retry changes nothing more.
    $count = count($this->odoo->records['product.template.attribute.line']);
    $change->forceFill(['status' => SubmissionStatus::Failed])->save();
    pushDishChange();
    expect($this->odoo->records['product.template.attribute.line'])->toHaveCount($count);
});

it('holds a new extra price from the manager until back office approves', function () {
    ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ($this->form)(['Kematangan' => ['Medium' => 0, 'Well Done' => 0], 'Ukuran' => ['Small' => 0, 'Reguler' => 25000]]))
        ->assertSessionHas('notice', 'Perubahan Sirloin Wagyu menunggu persetujuan back office, karena harga tambahan pilihannya berubah.');

    expect(dishChange()->status)->toBe(SubmissionStatus::Held);
    Queue::assertNotPushed(PushSubmissionToOdoo::class);
    ($this->office)()->get('/persetujuan')->assertInertia(fn ($page) => $page->where('items.0.facts.0', ['Pilihan', 'Ukuran Reguler +Rp 23.000 → +Rp 25.000']));

    ($this->office)()->post('/persetujuan/'.dishChange()->id.'/setujui')->assertSessionHasNoErrors();
    pushDishChange();
    expect(odooExtra($this->odoo, 754, 41))->toBe(25000.0);
});

it('takes a value or a whole group off a dish at once', function () {
    ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ($this->form)(['Kematangan' => ['Medium' => 0]]))
        ->assertSessionHas('notice', 'Perubahan Sirloin Wagyu dikirim ke kasir.');

    expect(dishChange()->payload['summary'])->toBe('Sirloin Wagyu: pilihan Kematangan −Well Done, −Ukuran');
    pushDishChange();
    expect(odooLines($this->odoo, 754))->toBe([8 => [30]])
        ->and(odooExtra($this->odoo, 754, 31))->toBeNull()
        ->and(odooExtra($this->odoo, 754, 41))->toBeNull();
});

it('lets back office change extra prices at once', function () {
    ($this->office)()->put("/menu/item/{$this->sirloin->id}", ($this->form)(['Kematangan' => ['Medium' => 0, 'Well Done' => 0], 'Ukuran' => ['Small' => 0, 'Reguler' => 25000]]))
        ->assertSessionHas('notice', 'Perubahan Sirloin Wagyu dikirim ke kasir.');

    expect(dishChange()->status)->toBe(SubmissionStatus::Pending);
    pushDishChange();
    expect(odooExtra($this->odoo, 754, 41))->toBe(25000.0)
        ->and(collect($this->odoo->records['mail.message'])->sole()['body'])->toContain('oleh Ani (back office)');
});

it('works out extra prices before tax when the outlet shows prices with tax', function () {
    $this->t['outlet']->forceFill(['pos_tax_included' => true])->save();
    $this->sirloin->update(['display_price' => 223300, 'options' => array_map(fn ($o) => [...$o, 'values' => array_map(
        fn ($v) => [...$v, 'display_extra' => (int) round($v['price_extra'] * 1.1)], $o['values'])], $this->sirloin->options)]);

    ($this->office)()->put("/menu/item/{$this->sirloin->id}", ($this->form)(['Kematangan' => ['Medium' => 0, 'Well Done' => 0], 'Ukuran' => ['Small' => 0, 'Reguler' => 27500]], ['price' => 223300]));

    $ukuran = collect(dishChange()->payload['values']['options'])->firstWhere('attribute_id', 13);
    expect($ukuran['values'][1])->toMatchArray(['value_id' => 41, 'extra' => 25000, 'display_extra' => 27500]);
});

it('adds a new dish with its choices', function () {
    ($this->office)()->post("/menu/{$this->t['outlet']->id}/baru", ['client_ref' => (string) Str::uuid(), 'name' => 'Striploin Wagyu',
        'menu_category_id' => $this->steaks->id, 'price' => 215000,
        'options' => ($this->opts)(['Kematangan' => ['Medium' => 0], 'Ukuran' => ['Reguler' => 20000], 'Catatan' => ['Tanpa sayur' => 0]])])
        ->assertSessionHasNoErrors();

    $change = pushDishChange();
    $new = collect($this->odoo->records['product.template'])->firstWhere('name', 'Striploin Wagyu');
    expect(odooLines($this->odoo, $new['id']))->toBe([8 => [30], 13 => [41], 20 => [61]])
        ->and(odooExtra($this->odoo, $new['id'], 41))->toBe(20000.0);

    $change->forceFill(['status' => SubmissionStatus::Failed])->save();
    pushDishChange();
    expect(collect($this->odoo->records['product.template'])->where('name', 'Striploin Wagyu'))->toHaveCount(1)
        ->and(odooLines($this->odoo, $new['id']))->toHaveCount(3);
});

it('shows the choices of a new dish to back office for approval', function () {
    ($this->boss)()->post('/staf/kelola/menu', ['client_ref' => (string) Str::uuid(), 'name' => 'Striploin Wagyu', 'menu_category_id' => $this->steaks->id,
        'price' => 215000, 'options' => ($this->opts)(['Kematangan' => ['Medium' => 0, 'Well Done' => 0], 'Ukuran' => ['Reguler' => 20000]])]);

    expect(dishChange()->status)->toBe(SubmissionStatus::Held);
    ($this->office)()->get('/persetujuan')->assertInertia(fn ($page) => $page->where('items.0.title', 'Menu baru · Striploin Wagyu')
        ->where('items.0.facts.3', ['Pilihan', 'Kematangan: Medium, Well Done · Ukuran: Reguler +Rp 20.000']));
});

it('leaves the choices alone when the form does not send them', function () {
    $data = ($this->form)([], ['name' => 'Sirloin Wagyu MB5']);
    unset($data['options']);

    ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", $data)->assertSessionHasNoErrors();

    expect(dishChange()->payload['values'])->not->toHaveKey('options');
    pushDishChange();
    expect(odooLines($this->odoo, 754))->toBe([8 => [30, 31], 13 => [40, 41]]);
});

it('says when nothing changed', function () {
    ($this->boss)()->put("/staf/kelola/menu/{$this->sirloin->id}", ($this->form)($this->now))
        ->assertSessionHas('notice', 'Sirloin Wagyu tidak berubah.');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('checks the choices', function ($options) {
    $options = $options instanceof Closure ? $options->call($this) : $options;

    ($this->office)()->put("/menu/item/{$this->sirloin->id}", [...($this->form)([]), 'options' => $options])
        ->assertSessionHasErrors();

    expect(Submission::withoutTenancy()->count())->toBe(0);
})->with([
    'a group without values' => [fn () => [['group_id' => $this->groups['Saus']->id, 'values' => []]]],
    'a value of another group' => [fn () => [['group_id' => $this->groups['Saus']->id, 'values' => [['value_id' => $this->groups['Ukuran']->values[0]->id, 'extra' => 0]]]]],
    'an unknown group' => [fn () => [['group_id' => 999999, 'values' => [['value_id' => $this->groups['Saus']->values[0]->id, 'extra' => 0]]]]],
    'a group twice' => [fn () => [
        ['group_id' => $this->groups['Saus']->id, 'values' => [['value_id' => $this->groups['Saus']->values[0]->id, 'extra' => 0]]],
        ['group_id' => $this->groups['Saus']->id, 'values' => [['value_id' => $this->groups['Saus']->values[1]->id, 'extra' => 0]]]]],
    'a negative extra' => [fn () => [['group_id' => $this->groups['Saus']->id, 'values' => [['value_id' => $this->groups['Saus']->values[0]->id, 'extra' => -1000]]]]],
]);

it('does not change choices it cannot match with the shared list', function () {
    OptionGroup::withoutTenancy()->where('odoo_attribute_id', 13)->update(['active' => false]);

    ($this->office)()->get('/menu')->assertInertia(fn ($page) => $page->where('categories.0.items.0.options_known', false));
    ($this->office)()->put("/menu/item/{$this->sirloin->id}", ($this->form)(['Kematangan' => ['Medium' => 0]]))
        ->assertSessionHasErrors(['options' => 'Pilihan Sirloin Wagyu belum tersalin dari Odoo. Coba lagi setelah sinkron menu.']);
    expect(MenuItem::withoutTenancy()->find($this->sirloin->id)->options)->toHaveCount(2);
});
