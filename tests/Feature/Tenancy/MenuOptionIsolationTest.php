<?php

use App\Models\OptionGroup;
use App\Models\OptionValue;
use App\Models\Submission;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// The shared list of choices belongs to one tenant (its own Odoo): back office neither sees nor changes another
// tenant's groups and values, and a dish cannot be given another tenant's choices.

beforeEach(function () {
    Queue::fake();
    $this->a = makeTenant('Obonk');
    $this->a['outlet']->forceFill(['odoo_pos_config_id' => 1, 'odoo_company_id' => 30])->save();
    $this->groupA = makeOptionGroup($this->a, ['odoo_attribute_id' => 8, 'name' => 'Kematangan'], [30 => 'Medium']);
    $category = makeMenuCategory($this->a, ['name' => 'Steak']);
    $this->dish = makeMenuItem($this->a, ['menu_category_id' => $category->id, 'name' => 'Sirloin', 'options' => []]);
    $this->category = $category;

    $this->b = makeTenant('Resto Lain');
    $this->groupB = makeOptionGroup($this->b, ['odoo_attribute_id' => 8, 'name' => 'Rahasia B'], [30 => 'Isi B']);
});

it('lists only the tenant\'s own groups', function () {
    $this->actingAs($this->a['user'])->get('/menu/pilihan')->assertOk()
        ->assertInertia(fn ($page) => $page->has('groups', 1)->where('groups.0.name', 'Kematangan'));
    $this->actingAs($this->a['user'])->get('/menu')->assertOk()
        ->assertInertia(fn ($page) => $page->has('library', 1)->where('library.0.name', 'Kematangan'));
});

it('cannot change another tenant\'s groups or values', function () {
    $as = $this->actingAs($this->a['user']);
    $valueB = $this->groupB->values[0];

    $as->post("/menu/pilihan/{$this->groupB->id}/isi", ['client_ref' => (string) Str::uuid(), 'name' => 'X'])->assertNotFound();
    $as->put("/menu/pilihan/{$this->groupB->id}", ['client_ref' => (string) Str::uuid(), 'name' => 'X'])->assertNotFound();
    $as->post("/menu/pilihan/{$this->groupB->id}/urutan", ['client_ref' => (string) Str::uuid(), 'value_ids' => [$valueB->id]])->assertNotFound();
    $as->put("/menu/pilihan/isi/{$valueB->id}", ['client_ref' => (string) Str::uuid(), 'name' => 'X'])->assertNotFound();
    // Ordering one's own group with another tenant's value is refused too.
    $as->post("/menu/pilihan/{$this->groupA->id}/urutan", ['client_ref' => (string) Str::uuid(), 'value_ids' => [$valueB->id]])->assertSessionHasErrors('value_ids');

    expect(Submission::withoutTenancy()->count())->toBe(0)
        ->and(OptionGroup::withoutTenancy()->find($this->groupB->id)->name)->toBe('Rahasia B')
        ->and(OptionValue::withoutTenancy()->find($valueB->id)->name)->toBe('Isi B');
});

it('does not give a dish another tenant\'s choices', function () {
    $form = fn (array $options) => ['client_ref' => (string) Str::uuid(), 'name' => 'Sirloin', 'menu_category_id' => $this->category->id,
        'price' => (int) $this->dish->display_price, 'options' => $options];

    $this->actingAs($this->a['user'])->put("/menu/item/{$this->dish->id}", $form([['group_id' => $this->groupB->id,
        'values' => [['value_id' => $this->groupB->values[0]->id, 'extra' => 0]]]]))->assertSessionHasErrors();
    $this->actingAs($this->a['user'])->put("/menu/item/{$this->dish->id}", $form([['group_id' => $this->groupA->id,
        'values' => [['value_id' => $this->groupB->values[0]->id, 'extra' => 0]]]]))->assertSessionHasErrors();

    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('keeps the list out of reach without a tenant in context', function () {
    app(CurrentTenant::class)->set(null);

    expect(OptionGroup::count())->toBe(0)->and(OptionValue::count())->toBe(0)
        ->and(OptionGroup::withoutTenancy()->count())->toBe(2);
});
