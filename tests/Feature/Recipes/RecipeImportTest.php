<?php

use App\Models\Outlet;
use App\Models\Recipe;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\File;

// Standard recipes come from the back office Excel files (read by tools/resep/baca_resep.py): one book per outlet,
// or the central kitchen's. Importing again follows the file, but keeps what back office already set per recipe.

beforeEach(function () {
    $this->t = makeTenant('Obonk');
    $this->outlet = $this->t['outlet'];
    $this->recipes = fn () => app(CurrentTenant::class)->run($this->t['tenant']->id,
        fn () => Recipe::with(['lines', 'menuItem'])->orderBy('id')->get()->keyBy(fn (Recipe $r) => $r->name.($r->variant ? " [{$r->variant}]" : '')));
    $this->book = recipeBook([
        ['CP STEAK BAKAR & PAN', 'SIRLOIN WAGYU · REGULER GRILLED', [['AUS SIRLOIN MB 3', 1, 'PORSI'], ['BBQ SAUCE ML', 60, 'GR']], ['variant' => 'Side dish lama']],
        ['CP STEAK BAKAR & PAN', 'SIRLOIN WAGYU · REGULER PANSEARED (BLACKPEPPER SAUCE ML)', [['AUS SIRLOIN MB 3', 1, 'PORSI'], ['BLACKPEPPER SAUCE ML', 50, 'ML']], ['variant' => 'Side dish baru']],
        ['CP SNACK TAMBAHAN', 'MASHED POTATO', [['KENTANG KG', 160, 'GR']]],
        ['CP MENU NASI', 'NASI', [['BERAS KG', 1, 'KG']], ['note' => 'UNTUK 18 PORSI @160 GR']],
        ['SAUCE & CONDIMENT', 'BBQ SAUCE', [['SAOS TOMAT', 5700, 'GR']], ['yield' => ['qty' => 7.5, 'unit' => 'KG']]],
        ['CP EXTRA', 'TUMIS KANGKUNG', [['KANGKUNG', 1, 'IKAT'], ['MASHED POTATO GR', 80, 'GR']]],
    ]);
});

it('imports an outlet\'s recipes with their kind, version, yield, and menu', function () {
    makeMenuItem($this->t); // Sirloin Wagyu, Saus Black Pepper = 21
    makeMenuItem($this->t, ['name' => 'Mashed Potato', 'options' => []]);

    $summary = importRecipeBook($this->t, $this->book, $this->outlet);
    $recipes = ($this->recipes)();

    expect($summary)->toMatchArray(['created' => 6, 'updated' => 0, 'removed' => 0])
        ->and($recipes)->toHaveCount(6)
        ->and($recipes['SIRLOIN WAGYU · REGULER GRILLED [Side dish lama]']->active)->toBeFalse()
        ->and($recipes['SIRLOIN WAGYU · REGULER PANSEARED (BLACKPEPPER SAUCE ML) [Side dish baru]'])->toMatchArray(['active' => true, 'kind' => 'menu', 'menu_options' => [21]])
        ->and($recipes['SIRLOIN WAGYU · REGULER PANSEARED (BLACKPEPPER SAUCE ML) [Side dish baru]']->menuItem->name)->toBe('Sirloin Wagyu')
        ->and($recipes['SIRLOIN WAGYU · REGULER PANSEARED (BLACKPEPPER SAUCE ML) [Side dish baru]']->lines->pluck('name')->all())->toBe(['AUS SIRLOIN MB 3', 'BLACKPEPPER SAUCE ML'])
        // Used in another recipe: made in the outlet, even when it is also sold.
        ->and($recipes['MASHED POTATO']->only(['kind', 'yield_qty', 'yield_unit']))->toBe(['kind' => 'olahan', 'yield_qty' => null, 'yield_unit' => null])
        ->and($recipes['MASHED POTATO']->menuItem->name)->toBe('Mashed Potato')
        ->and($recipes['BBQ SAUCE']->only(['kind', 'yield_qty', 'yield_unit']))->toBe(['kind' => 'olahan', 'yield_qty' => '7.5000', 'yield_unit' => 'kg'])
        ->and($recipes['NASI']->only(['kind', 'yield_qty', 'yield_unit', 'note']))->toBe(['kind' => 'menu', 'yield_qty' => '18.0000', 'yield_unit' => 'porsi', 'note' => 'UNTUK 18 PORSI @160 GR'])
        ->and($recipes['TUMIS KANGKUNG']->menu_item_id)->toBeNull();
});

it('follows the file when imported again but keeps what back office set', function () {
    importRecipeBook($this->t, $this->book, $this->outlet);
    $kangkung = ($this->recipes)()['TUMIS KANGKUNG'];
    $menu = makeMenuItem($this->t, ['name' => 'Kangkung Tumis', 'options' => []]);
    $kangkung->forceFill(['menu_item_id' => $menu->id, 'yield_qty' => 2, 'yield_unit' => 'porsi', 'reviewed_at' => now(), 'reviewed_by' => $this->t['user']->id])->save();

    $book = $this->book;
    $book['recipes'][5]['lines'][0]['qty'] = 2;   // TUMIS KANGKUNG changed in the file
    unset($book['recipes'][3]);                    // NASI no longer in the file
    $book['recipes'] = array_values($book['recipes']);
    $summary = importRecipeBook($this->t, $book, $this->outlet);
    $recipes = ($this->recipes)();

    expect($summary)->toMatchArray(['created' => 0, 'updated' => 5, 'removed' => 1])
        ->and($recipes)->not->toHaveKey('NASI')
        ->and($recipes['TUMIS KANGKUNG']->lines->first()->qty)->toBe('2.0000')
        ->and($recipes['TUMIS KANGKUNG']->only(['menu_item_id', 'yield_qty', 'yield_unit']))->toBe(['menu_item_id' => $menu->id, 'yield_qty' => '2.0000', 'yield_unit' => 'porsi']);
});

it('imports the central kitchen\'s recipes as production without an outlet', function () {
    importRecipeBook($this->t, recipeBook([
        ['PRODUKSI BEBEK', 'BUMBU TUMBUK JAKARTA', [['BAWANG PUTIH', 1500, 'GR']]],
        ['PRODUKSI BEBEK', 'KEPALA BEBEK JAKARTA', [['KEPALA BEBEK', 120, 'PCS'], ['BUMBU TUMBUK JAKARTA', 1200, 'GR']], ['yield' => ['qty' => 120, 'unit' => 'PCS']]],
    ], 'DAPUR PUSAT'));

    $recipes = ($this->recipes)();
    expect($recipes->pluck('outlet_id')->unique()->all())->toBe([null])
        ->and($recipes->pluck('kind')->unique()->all())->toBe(['produksi'])
        ->and($recipes['KEPALA BEBEK JAKARTA']->only(['yield_qty', 'yield_unit']))->toBe(['yield_qty' => '120.0000', 'yield_unit' => 'pcs']);
});

it('imports a book into the outlets named on the command line', function () {
    $file = storage_path('framework/testing/resep-bebek.json');
    File::ensureDirectoryExists(dirname($file));
    File::put($file, json_encode(recipeBook([['CP BEBEK', 'BEBEK GORENG', [['PAHA BEBEK SPEK A 1 PORSI', 1, 'PORSI']]]], 'BEBEK')));
    $this->outlet->update(['name' => 'Bebek H. Slamet Buaran']);
    makeOutlet($this->t, ['name' => 'Bebek H. Slamet Kartini']);

    $this->artisan('koki:impor-resep', ['file' => $file, '--outlet' => ['Bebek H. Slamet Buaran', 'Bebek H. Slamet Kartini']])
        ->expectsOutputToContain('Bebek H. Slamet Kartini: 1 resep baru')
        ->assertSuccessful();

    expect(($this->recipes)())->toHaveCount(1); // keyed by name
    expect(Recipe::withoutTenancy()->count())->toBe(2);
});

it('refuses an outlet name that two tenants share unless the tenant is named', function () {
    $file = storage_path('framework/testing/resep-solo.json');
    File::ensureDirectoryExists(dirname($file));
    File::put($file, json_encode(recipeBook([['CP NASI', 'NASI', [['BERAS', 1, 'KG']]]])));
    $other = makeTenant('Resto Lain');
    $this->outlet->update(['name' => 'Obonk Solo']);
    app(CurrentTenant::class)->run($other['tenant']->id, fn () => Outlet::find($other['outlet']->id)->update(['name' => 'Obonk Solo']));

    $this->artisan('koki:impor-resep', ['file' => $file, '--outlet' => ['Obonk Solo']])->assertFailed();
    $this->artisan('koki:impor-resep', ['file' => $file, '--outlet' => ['Obonk Solo'], '--tenant' => 'Obonk'])->assertSuccessful();

    expect(Recipe::withoutTenancy()->pluck('tenant_id')->all())->toBe([$this->t['tenant']->id]);
});

it('imports the central kitchen of a tenant', function () {
    $file = storage_path('framework/testing/resep-dapur.json');
    File::ensureDirectoryExists(dirname($file));
    File::put($file, json_encode(recipeBook([['PRODUKSI OBONK', 'MIXED VEGETABLE PACK ISI 2 KG', [['WORTEL KG', 0.5, 'KG']]]], 'DAPUR PUSAT')));

    $this->artisan('koki:impor-resep', ['file' => $file, '--dapur-pusat' => true, '--tenant' => 'Obonk'])
        ->expectsOutputToContain('Dapur pusat: 1 resep baru')
        ->assertSuccessful();

    expect(Recipe::withoutTenancy()->first())->toMatchArray(['outlet_id' => null, 'kind' => 'produksi']);
});
