<?php

use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Submission;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Str;

// The manager's menu screen reaches only the dishes of their device's outlet and the tenant's own categories: another
// tenant's dish or category, or another outlet's dish, is not found, and nothing is queued for Odoo.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->a['outlet']->forceFill(['odoo_pos_config_id' => 1, 'odoo_company_id' => 30])->save();
    $this->category = makeMenuCategory($this->a);
    makeMenuItem($this->a, ['menu_category_id' => $this->category->id, 'name' => 'Sirloin Wagyu']);
    $manager = makeStaff($this->a, '9090', ['name' => 'Budi', 'role' => 'lead']);
    [, $token] = makeDevice($this->a);
    $this->withCookie(config('staff.device_cookie'), $token)->post('/staf/masuk', ['staff_member_id' => $manager->id, 'pin' => '9090']);
    $this->staff = $this->withCookie(config('staff.device_cookie'), $token);

    $this->b = makeTenant('Resto Lain');
    $this->otherCategory = makeMenuCategory($this->b);
    $this->otherItem = makeMenuItem($this->b, ['menu_category_id' => $this->otherCategory->id, 'name' => 'Rahasia B']);
    $bali = app(CurrentTenant::class)->run($this->a['tenant']->id, fn () => Outlet::factory()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Obonk Bali']));
    $this->baliItem = makeMenuItem(['tenant' => $this->a['tenant'], 'outlet' => $bali], ['menu_category_id' => $this->category->id, 'name' => 'Menu Bali']);
});

it('does not list or change another tenant\'s or another outlet\'s dishes', function () {
    $this->staff->get('/staf/kelola/menu')->assertInertia(fn ($page) => $page->has('categories', 1)->has('categories.0.items', 1)
        ->where('categories.0.items.0.name', 'Sirloin Wagyu')->has('choices', 1));

    foreach ([$this->otherItem, $this->baliItem] as $item) {
        $this->staff->post("/staf/kelola/menu/{$item->id}/kosong", ['kosong' => true])->assertNotFound();
        $this->staff->post("/staf/kelola/menu/{$item->id}/hapus", ['client_ref' => (string) Str::uuid()])->assertNotFound();
        $this->staff->put("/staf/kelola/menu/{$item->id}", ['client_ref' => (string) Str::uuid(), 'name' => 'X', 'menu_category_id' => $this->category->id, 'price' => 1000])
            ->assertNotFound();
        expect(MenuItem::withoutTenancy()->find($item->id)->unavailable_at)->toBeNull();
    }
    expect(Submission::withoutTenancy()->count())->toBe(0);
});

it('does not take another tenant\'s category or dish for a new dish', function () {
    $this->staff->post('/staf/kelola/menu', ['client_ref' => (string) Str::uuid(), 'name' => 'Baru', 'menu_category_id' => $this->otherCategory->id, 'price' => 1000])
        ->assertSessionHasErrors('menu_category_id');
    $this->staff->post('/staf/kelola/menu', ['client_ref' => (string) Str::uuid(), 'name' => 'Baru', 'menu_category_id' => $this->category->id, 'price' => 1000,
        'like_item_id' => $this->otherItem->id])->assertSessionHasErrors('like_item_id');
    $this->staff->post('/staf/kelola/menu', ['client_ref' => (string) Str::uuid(), 'name' => 'Baru', 'menu_category_id' => $this->category->id, 'price' => 1000,
        'like_item_id' => $this->baliItem->id])->assertSessionHasErrors('like_item_id');

    expect(Submission::withoutTenancy()->count())->toBe(0);
});
