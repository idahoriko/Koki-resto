<?php

use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Recipes\RecipeCosting;
use App\Tenancy\CurrentTenant;

// HPP per resep: every ingredient line is priced at what the product costs at the outlet's Odoo company (per unit
// of the product), after converting the recipe's unit (GR, ML, PORSI) to the product's unit (kg, L, pcs). Sauces and
// sides made in the outlet are priced from their own recipe and yield; the central kitchen prices at head office cost.

beforeEach(function () {
    $this->t = makeTenant('Obonk');
    $this->outlet = $this->t['outlet']; // Odoo company 24
    $this->product = fn (string $name, string $uom, float $cost, array $attrs = []) => makeProduct($this->t, [
        'name' => $name, 'uom' => $uom, 'unit_cost' => $cost + 1000, 'costs' => [24 => $cost], ...$attrs,
    ]);
    $this->cost = function (string $name, $outlet = 'outlet') {
        return app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($name, $outlet) {
            $scope = $outlet === 'outlet' ? $this->outlet : null;
            $recipe = Recipe::where('outlet_id', $scope?->id)->where('name', $name)->firstOrFail();

            return app(RecipeCosting::class)->book($scope)->cost($recipe);
        });
    };
});

it('prices ingredients at the outlet\'s cost after converting grams to kilograms and portions to pieces', function () {
    ($this->product)('PICANHA 200 gr', 'pcs', 36000);
    ($this->product)('BAWANG BOMBAY KG', 'kg', 20000);
    ($this->product)('MINYAK GORENG SANCO PACK 2 LITER', 'L', 18000);
    importRecipeBook($this->t, recipeBook([
        ['CP STEAK', 'PICANHA MELTIQUE · REGULER GRILLED', [['PICANHA 200 GR', 1, 'PORSI'], ['BAWANG BOMBAY KG', 50, 'GR'], ['MINYAK GORENG SANCO PACK 2 LITER', 64, 'ML']]],
    ]), $this->outlet);

    $cost = ($this->cost)('PICANHA MELTIQUE · REGULER GRILLED');

    expect($cost['total'])->toBe(38152.0)
        ->and($cost['complete'])->toBeTrue()
        ->and($cost['per_unit'])->toBe(38152.0)
        ->and($cost['yield_unit'])->toBe('porsi')
        ->and(collect($cost['lines'])->map(fn ($l) => [$l['source'], $l['target_qty'], $l['target_unit'], $l['cost']])->all())->toBe([
            ['product', 1.0, 'pcs', 36000.0],
            ['product', 0.05, 'kg', 1000.0],
            ['product', 0.064, 'L', 1152.0],
        ]);
});

it('prices a sauce made in the outlet from its own recipe and yield', function () {
    ($this->product)('BBQ SAUCE RESEP ISI 1,455 KG', 'kg', 60000);
    ($this->product)('SAOS TOMAT ABC GERIGEN 5,7 KG', 'kg', 14000);
    ($this->product)('PICANHA 200 gr', 'pcs', 36000);
    importRecipeBook($this->t, recipeBook([
        ['CP STEAK', 'PICANHA MELTIQUE', [['PICANHA 200 GR', 1, 'PORSI'], ['BBQ SAUCE ML', 60, 'GR']]],
        ['SAUCE & CONDIMENT', 'BBQ SAUCE', [['BBQ SAUCE RESEP ISI 1,455 KG', 1455, 'GR'], ['SAOS TOMAT ABC GERIGEN 5,7 KG', 5700, 'GR'], ['AIR ISI ULANG', 300, 'ML']],
            ['yield' => ['qty' => 7.5, 'unit' => 'KG']]],
    ]), $this->outlet);
    app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => RecipeIngredient::create(['name_key' => 'AIR ISI ULANG', 'ignored' => true]));

    $sauce = ($this->cost)('BBQ SAUCE');
    $steak = ($this->cost)('PICANHA MELTIQUE');

    // 1,455 kg x 60.000 + 5,7 kg x 14.000 = 167.100 for 7,5 kg: Rp 22,28 per gram.
    expect($sauce['total'])->toBe(167100.0)
        ->and($sauce['per_unit'])->toBe(22280.0)
        ->and($sauce['yield_unit'])->toBe('kg')
        ->and($sauce['lines'][2]['source'])->toBe('ignored')
        ->and($steak['lines'][1])->toMatchArray(['source' => 'olahan', 'target' => 'BBQ SAUCE', 'target_qty' => 0.06, 'target_unit' => 'kg', 'cost' => 1336.8])
        ->and($steak['total'])->toBe(37336.8)
        ->and($steak['complete'])->toBeTrue();
});

it('estimates a sauce\'s yield from its ingredients when the recipe has none, and says so', function () {
    ($this->product)('JAMUR KANCING KG', 'kg', 40000);
    ($this->product)('MASTER GOURMET MERAH PACK 1 LITER', 'L', 30000);
    importRecipeBook($this->t, recipeBook([
        ['CP STEAK', 'SIRLOIN · PANSEARED', [['MUSHROOMS CREAM SC ML', 50, 'ML']]],
        ['SAUCE & CONDIMENT', 'MUSHROOMS CREAM SC', [['JAMUR KANCING KG', 150, 'GR'], ['MASTER GOURMET MERAH PACK 1 LITER', 400, 'ML']]],
    ]), $this->outlet);

    $sauce = ($this->cost)('MUSHROOMS CREAM SC');
    $steak = ($this->cost)('SIRLOIN · PANSEARED');

    // 6.000 + 12.000 = 18.000 for an estimated 550 g (grams and millilitres counted alike).
    expect($sauce['total'])->toBe(18000.0)
        ->and($sauce['yield_qty'])->toBe(550.0)
        ->and($sauce['yield_unit'])->toBe('g')
        ->and($sauce['yield_estimated'])->toBeTrue()
        ->and($sauce['warnings'])->toContain('Hasil resep belum diisi: diperkirakan dari jumlah bahan (550 g).')
        ->and(round($steak['total'], 2))->toBe(1636.36)
        ->and($steak['complete'])->toBeTrue()
        ->and($steak['warnings'])->toContain('MUSHROOMS CREAM SC ML: hasil olahan masih perkiraan.');
});

it('keeps a recipe incomplete while an ingredient is unmatched or its unit cannot be converted', function () {
    ($this->product)('TELUR AYAM KG', 'kg', 28000);
    importRecipeBook($this->t, recipeBook([
        ['CP SNACK', 'CHICKEN STRIPS', [['CHICKEN HP 60 GR', 1, 'PORSI'], ['TELUR AYAM KG', 1, 'BTR'], ['TEPUNG PANKO GR', null, 'GR']]],
    ]), $this->outlet);

    $cost = ($this->cost)('CHICKEN STRIPS');

    expect($cost['complete'])->toBeFalse()
        ->and($cost['total'])->toBe(0.0)
        ->and(collect($cost['lines'])->pluck('issue')->all())->toBe([
            'Bahan belum dicocokkan dengan produk Odoo.',
            'Satuan butir tidak bisa diubah ke kg: isi "per satuan" di Pencocokan bahan.',
            'Jumlah tidak terbaca.',
        ]);
});

it('uses back office\'s ingredient match and its amount per recipe unit', function () {
    $egg = ($this->product)('TELUR AYAM KG', 'kg', 28000);
    $chicken = ($this->product)('CHICKEN HP 60 gr (SOLO)', 'pcs', 7000);
    importRecipeBook($this->t, recipeBook([
        ['CP SNACK', 'CHICKEN STRIPS', [['CHICKEN HP 60 GR', 1, 'PORSI'], ['TELUR AYAM KG', 2, 'BTR']]],
    ]), $this->outlet);
    app(CurrentTenant::class)->run($this->t['tenant']->id, function () use ($egg, $chicken) {
        RecipeIngredient::create(['name_key' => 'CHICKEN HP 60 GR', 'product_id' => $chicken->id]);
        RecipeIngredient::create(['name_key' => 'TELUR AYAM KG', 'product_id' => $egg->id, 'factor' => 0.06, 'factor_unit' => 'butir']);
    });

    $cost = ($this->cost)('CHICKEN STRIPS');

    expect($cost['complete'])->toBeTrue()
        ->and($cost['lines'][1])->toMatchArray(['target_qty' => 0.12, 'target_unit' => 'kg', 'cost' => 3360.0])
        ->and($cost['total'])->toBe(10360.0);
});

it('matches an ingredient to the outlet\'s own product when two products differ only by outlet', function () {
    ($this->product)('AJINOMOTO PACK 1 KG (JKT)', 'kg', 50000, ['odoo_company_ids' => [99]]);
    ($this->product)('AJINOMOTO PACK 1 KG (SOLO)', 'kg', 40000, ['odoo_company_ids' => [24]]);
    importRecipeBook($this->t, recipeBook([['CP NASI', 'NASI GORENG', [['AJINOMOTO PACK 1 KG', 10, 'GR']]]]), $this->outlet);

    expect(($this->cost)('NASI GORENG')['lines'][0])->toMatchArray(['target' => 'AJINOMOTO PACK 1 KG (SOLO)', 'cost' => 400.0]);
});

it('prices the central kitchen at head office cost, per unit of what it makes', function () {
    ($this->product)('KECAP MANIS ABC', 'kg', 20000);
    ($this->product)('MINYAK WIJEN ABC', 'L', 90000);
    ($this->product)('BBQ SAUCE RESEP ISI 1,455 KG', 'kg', 60000, ['costs' => [24 => 60000, 25 => 64000]]);
    importRecipeBook($this->t, recipeBook([
        ['PRODUKSI OBONK', 'BBQ SAUCE RESEP ISI 1,455 KG', [['KECAP MANIS ABC', 560, 'GR'], ['MINYAK WIJEN ABC', 390, 'ML']],
            ['yield' => ['qty' => 1.455, 'unit' => 'KG']]],
    ], 'DAPUR PUSAT'));

    $cost = ($this->cost)('BBQ SAUCE RESEP ISI 1,455 KG', null);

    // unit_cost = cost + 1000: 0,56 x 21.000 + 0,39 x 91.000 = 47.250 for 1,455 kg.
    expect($cost['total'])->toBe(47250.0)
        ->and(round($cost['per_unit'], 2))->toBe(32474.23)
        ->and($cost['output'])->toMatchArray(['name' => 'BBQ SAUCE RESEP ISI 1,455 KG', 'unit' => 'kg', 'outlet_cost' => 62000.0]);
});

it('sets food cost against the menu price with the chosen options', function () {
    ($this->product)('AUS SIRLOIN MB 3 PORSI (M&M)', 'pcs', 70000);
    makeMenuItem($this->t); // Sirloin Wagyu Rp 179.000, Black Pepper +5.000
    importRecipeBook($this->t, recipeBook([
        ['CP STEAK', 'SIRLOIN WAGYU · REGULER PANSEARED (BLACKPEPPER SAUCE ML)', [['AUS SIRLOIN MB 3 PORSI (M&M)', 1, 'PORSI'], ['BLACKPEPPER SAUCE ML', 50, 'ML']]],
        ['SAUCE & CONDIMENT', 'BLACKPEPPER SAUCE', [['AUS SIRLOIN MB 3 PORSI (M&M)', 1, 'PORSI']], ['yield' => ['qty' => 1000, 'unit' => 'ML']]],
    ]), $this->outlet);

    $cost = ($this->cost)('SIRLOIN WAGYU · REGULER PANSEARED (BLACKPEPPER SAUCE ML)');

    // 70.000 + 50/1000 x 70.000 = 73.500 against 184.000.
    expect($cost['price'])->toBe(184000.0)
        ->and($cost['food_cost_pct'])->toBe(39.9);
});

it('matches an ingredient written without the product\'s unit or pack size when only one product fits', function () {
    ($this->product)('JAMUR KANCING KG', 'kg', 40000);
    ($this->product)('PAPAIN 1 KG', 'kg', 120000);
    // KOL comes by the kilo and by the head: grams can only be the kilo.
    ($this->product)('KOL KG', 'kg', 10000);
    ($this->product)('KOL PCS', 'pcs', 8000);
    // Two oregano packs both by weight: back office chooses.
    ($this->product)('OREGANO 20 GR', 'kg', 900000);
    ($this->product)('OREGANO PACK 100 GR', 'kg', 700000);
    importRecipeBook($this->t, recipeBook([
        ['CP STEAK', 'SAYUR PAN', [['JAMUR KANCING GR', 50, 'GR'], ['PAPAIN GR', 2, 'GR'], ['KOL GR', 100, 'GR'], ['OREGANO', 1, 'GR']]],
    ]), $this->outlet);

    $cost = ($this->cost)('SAYUR PAN');

    expect(collect($cost['lines'])->map(fn ($l) => [$l['source'], $l['target'], $l['cost']])->all())->toBe([
        ['product', 'JAMUR KANCING KG', 2000.0],
        ['product', 'PAPAIN 1 KG', 240.0],
        ['product', 'KOL KG', 1000.0],
        ['missing', null, 0.0],
    ]);
});

it('finds a sauce by the last part of its recipe name', function () {
    ($this->product)('LEMON KG', 'kg', 30000);
    importRecipeBook($this->t, recipeBook([
        ['CP SALMON', 'SALMON PANSEARED', [['SAUS LEMON ML', 50, 'ML']]],
        ['SAUCE', 'SAUCE SALMON · SAUS LEMON', [['LEMON KG', 1000, 'GR']], ['yield' => ['qty' => 1, 'unit' => 'LITER']]],
    ]), $this->outlet);

    $cost = ($this->cost)('SALMON PANSEARED');

    expect($cost['lines'][0])->toMatchArray(['source' => 'olahan', 'target' => 'SAUCE SALMON · SAUS LEMON', 'target_unit' => 'L', 'cost' => 1500.0]);
});

it('leaves food cost empty while a dish sold from a batch has its yield by weight, not by portion', function () {
    ($this->product)('KENTANG KG', 'kg', 20000);
    $menu = makeMenuItem($this->t, ['name' => 'French Fries', 'price' => 22000, 'options' => []]);
    importRecipeBook($this->t, recipeBook([
        ['CP STEAK', 'STEAK', [['FRENCH FRIES GR', 100, 'GR']]],
        ['CP SNACK', 'FRENCH FRIES', [['KENTANG KG', 2000, 'GR']], ['yield' => ['qty' => 1.5, 'unit' => 'KG']]],
    ]), $this->outlet);

    $fries = ($this->cost)('FRENCH FRIES');

    expect($fries)->toMatchArray(['price' => 22000.0, 'food_cost_pct' => null, 'yield_unit' => 'kg'])
        ->and(app(CurrentTenant::class)->run($this->t['tenant']->id, fn () => Recipe::where('name', 'FRENCH FRIES')->value('menu_item_id')))->toBe($menu->id);
});
