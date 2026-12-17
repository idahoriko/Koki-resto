<?php

use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\User;
use App\Tenancy\CurrentTenant;

// Back office "Resep & food cost": HPP per recipe and food cost % per outlet or for the central kitchen, each recipe's
// lines, and "Pencocokan bahan" where an ingredient name of the recipe files is matched to an Odoo product once.

beforeEach(function () {
    $this->t = makeTenant('Obonk');
    $this->outlet = $this->t['outlet'];
    $this->outlet->update(['name' => 'Obonk Solo']);
    $this->beef = makeProduct($this->t, ['name' => 'AUS SIRLOIN MB 3 PORSI (M&M)', 'uom' => 'pcs', 'unit_cost' => 70000, 'costs' => [24 => 70000]]);
    $this->onion = makeProduct($this->t, ['name' => 'BAWANG BOMBAY KG', 'uom' => 'kg', 'unit_cost' => 20000, 'costs' => [24 => 20000]]);
    $this->menu = makeMenuItem($this->t); // Sirloin Wagyu Rp 179.000
    importRecipeBook($this->t, recipeBook([
        ['CP STEAK', 'SIRLOIN WAGYU · GRILLED', [['AUS SIRLOIN MB 3 PORSI (M&M)', 1, 'PORSI'], ['BAWANG BOMBAY KG', 50, 'GR']]],
        ['CP STEAK', 'SIRLOIN WAGYU · PANSEARED', [['AUS SIRLOIN MB 3 PORSI (M&M)', 1, 'PORSI'], ['BAWANG BOMBY', 50, 'GR']]],
    ]), $this->outlet);
    importRecipeBook($this->t, recipeBook([
        ['PRODUKSI OBONK', 'BBQ SAUCE RESEP ISI 1,455 KG', [['BAWANG BOMBAY KG', 1, 'KG']], ['yield' => ['qty' => 1.455, 'unit' => 'KG']]],
    ], 'DAPUR PUSAT'));
    $this->recipe = fn (string $name) => app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Recipe::where('name', $name)->firstOrFail());
});

it('lists an outlet\'s recipes with HPP, menu price, food cost, and what is missing', function () {
    $this->actingAs($this->t['user'])->get("/resep?outlet={$this->outlet->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('resep/Index')
            ->where('scope', (string) $this->outlet->id)
            ->where('summary', ['recipes' => 2, 'complete' => 1, 'average_food_cost' => 39.7, 'unmatched' => 1])
            ->has('recipes', 2)
            ->where('recipes.0', fn ($r) => $r['name'] === 'SIRLOIN WAGYU · GRILLED' && $r['hpp'] == 71000 && $r['price'] == 179000
                && $r['food_cost_pct'] == 39.7 && $r['complete'] === true && $r['menu'] === 'Sirloin Wagyu')
            ->where('recipes.1', fn ($r) => $r['complete'] === false && $r['issues'] === 1));
});

it('lists the central kitchen\'s production with its cost per unit against what outlets pay', function () {
    makeProduct($this->t, ['name' => 'BBQ SAUCE RESEP ISI 1,455 KG', 'uom' => 'kg', 'unit_cost' => 50000, 'costs' => [24 => 60000]]);

    $this->actingAs($this->t['user'])->get('/resep?outlet=pusat')->assertOk()
        ->assertInertia(fn ($page) => $page->where('scope', 'pusat')
            ->has('recipes', 1)
            ->where('recipes.0', fn ($r) => $r['kind'] === 'produksi' && $r['hpp'] == 20000 && round($r['per_unit'], 2) == 13745.7
                && $r['yield'] === '1,455 kg' && $r['output']['name'] === 'BBQ SAUCE RESEP ISI 1,455 KG' && $r['output']['outlet_cost'] == 60000));
});

it('shows a recipe\'s lines and saves back office\'s menu, options, yield, and version', function () {
    $recipe = ($this->recipe)('SIRLOIN WAGYU · GRILLED');
    $this->actingAs($this->t['user'])->get("/resep/{$recipe->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('resep/Show')
            ->where('recipe.cost.total', 71000)
            ->has('recipe.cost.lines', 2)
            ->has('menuItems', 1));

    $this->actingAs($this->t['user'])->post("/resep/{$recipe->id}", [
        'menu_item_id' => $this->menu->id, 'menu_options' => [21], 'kind' => 'menu', 'active' => true, 'yield_qty' => 2, 'yield_unit' => 'porsi',
    ])->assertRedirect()->assertSessionHas('success');

    expect($recipe->fresh())->toMatchArray(['menu_options' => [21], 'yield_qty' => '2.0000', 'yield_unit' => 'porsi', 'reviewed_by' => $this->t['user']->id]);
});

it('refuses a menu of another outlet or an option the menu does not have', function () {
    $recipe = ($this->recipe)('SIRLOIN WAGYU · GRILLED');
    $other = makeMenuItem($this->t, ['outlet_id' => makeOutlet($this->t)->id]);

    $this->actingAs($this->t['user'])->post("/resep/{$recipe->id}", ['menu_item_id' => $other->id, 'kind' => 'menu', 'active' => true])
        ->assertSessionHasErrors('menu_item_id');
    $this->actingAs($this->t['user'])->post("/resep/{$recipe->id}", ['menu_item_id' => $this->menu->id, 'menu_options' => [999], 'kind' => 'menu', 'active' => true])
        ->assertSessionHasErrors('menu_options');
});

it('lists ingredient names with their match and a suggestion for the unmatched', function () {
    $this->actingAs($this->t['user'])->get('/resep/bahan')->assertOk()
        ->assertInertia(fn ($page) => $page->component('resep/Bahan')
            ->has('ingredients', 3)
            ->where('ingredients', fn ($list) => collect($list)->keyBy('key')['BAWANG BOMBY']['suggestion']['name'] === 'BAWANG BOMBAY KG'
                && collect($list)->keyBy('key')['BAWANG BOMBY']['match'] === null
                && collect($list)->keyBy('key')['BAWANG BOMBAY KG']['match']['name'] === 'BAWANG BOMBAY KG'
                && collect($list)->keyBy('key')['BAWANG BOMBAY KG']['recipes'] === 2));
});

it('matches an ingredient to a product, marks one as not costed, and puts it back on automatic', function () {
    $this->actingAs($this->t['user'])->post('/resep/bahan', ['key' => 'BAWANG BOMBY', 'product_id' => $this->onion->id])->assertRedirect();
    $this->actingAs($this->t['user'])->get("/resep?outlet={$this->outlet->id}")
        ->assertInertia(fn ($page) => $page->where('summary.complete', 2));

    $this->actingAs($this->t['user'])->post('/resep/bahan', ['key' => 'BAWANG BOMBY', 'ignored' => true])->assertRedirect();
    expect(RecipeIngredient::withoutTenancy()->first())->toMatchArray(['name_key' => 'BAWANG BOMBY', 'product_id' => null, 'ignored' => true]);

    $this->actingAs($this->t['user'])->post('/resep/bahan', ['key' => 'BAWANG BOMBY'])->assertRedirect();
    expect(RecipeIngredient::withoutTenancy()->count())->toBe(0);
});

it('refuses a name no recipe uses', function () {
    $this->actingAs($this->t['user'])->post('/resep/bahan', ['key' => 'TIDAK ADA', 'product_id' => $this->onion->id])->assertSessionHasErrors('key');
});

it('keeps recipes for back office and admin', function () {
    $viewer = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'viewer']);
    $recipe = ($this->recipe)('SIRLOIN WAGYU · GRILLED');

    $this->actingAs($viewer)->get('/resep')->assertForbidden();
    $this->actingAs($viewer)->get("/resep/{$recipe->id}")->assertForbidden();
    $this->actingAs($viewer)->post("/resep/{$recipe->id}", ['kind' => 'menu', 'active' => true])->assertForbidden();
    $this->actingAs($viewer)->get('/resep/bahan')->assertForbidden();
    $this->actingAs($viewer)->post('/resep/bahan', ['key' => 'BAWANG BOMBY', 'ignored' => true])->assertForbidden();
});
