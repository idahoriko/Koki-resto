<?php

use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Recipes\RecipeCosting;
use App\Tenancy\CurrentTenant;

// One tenant's recipes, ingredient matches, and products never show in, price, or change another tenant's.

beforeEach(function () {
    $this->a = makeTenant('Obonk');
    $this->b = makeTenant('Resto Lain');
    $this->onionA = makeProduct($this->a, ['name' => 'BAWANG BOMBAY KG', 'uom' => 'kg', 'unit_cost' => 20000, 'costs' => [24 => 20000]]);
    $this->onionB = makeProduct($this->b, ['name' => 'BAWANG BOMBAY KG', 'uom' => 'kg', 'unit_cost' => 99000, 'costs' => [24 => 99000]]);
    importRecipeBook($this->a, recipeBook([['CP NASI', 'NASI GORENG', [['BAWANG BOMBAY KG', 50, 'GR'], ['BAWANG BOMBY', 10, 'GR']]]]), $this->a['outlet']);
    importRecipeBook($this->b, recipeBook([['CP NASI', 'NASI GORENG B', [['BAWANG BOMBAY KG', 50, 'GR'], ['BAWANG BOMBY', 10, 'GR']]]]), $this->b['outlet']);
    $this->recipeOfB = app(CurrentTenant::class)->run($this->b['tenant']->id, fn () => Recipe::firstOrFail());
});

it('does not list or open another tenant\'s recipes', function () {
    $this->actingAs($this->a['user'])->get("/resep?outlet={$this->a['outlet']->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->has('recipes', 1)->where('recipes.0.name', 'NASI GORENG'));
    $this->actingAs($this->a['user'])->get("/resep?outlet={$this->b['outlet']->id}")->assertNotFound();
    $this->actingAs($this->a['user'])->get("/resep/{$this->recipeOfB->id}")->assertNotFound();
    $this->actingAs($this->a['user'])->post("/resep/{$this->recipeOfB->id}", ['kind' => 'menu', 'active' => false])->assertNotFound();

    expect($this->recipeOfB->fresh()->active)->toBeTrue();
});

it('prices only with the tenant\'s own products', function () {
    $cost = app(CurrentTenant::class)->run($this->a['tenant']->id,
        fn () => app(RecipeCosting::class)->book($this->a['outlet'])->cost(Recipe::firstOrFail()));

    expect($cost['lines'][0])->toMatchArray(['target_id' => $this->onionA->id, 'cost' => 1000.0]);
});

it('refuses another tenant\'s product as an ingredient match and keeps its matches apart', function () {
    $this->actingAs($this->a['user'])->post('/resep/bahan', ['key' => 'BAWANG BOMBY', 'product_id' => $this->onionB->id])
        ->assertSessionHasErrors('product_id');
    $this->actingAs($this->b['user'])->post('/resep/bahan', ['key' => 'BAWANG BOMBY', 'product_id' => $this->onionB->id])->assertRedirect();

    expect(RecipeIngredient::withoutTenancy()->pluck('tenant_id')->all())->toBe([$this->b['tenant']->id]);
    $this->actingAs($this->a['user'])->get('/resep/bahan')
        ->assertInertia(fn ($page) => $page->where('ingredients', fn ($list) => collect($list)->keyBy('key')['BAWANG BOMBY']['match'] === null));
});
