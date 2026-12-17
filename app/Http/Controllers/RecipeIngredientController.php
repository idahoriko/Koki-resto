<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Recipes\Names;
use App\Recipes\RecipeCosting;
use App\Recipes\Units;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office "Pencocokan bahan": every ingredient name the recipe files use (once, however many recipes and outlets
 * use it), with what it is priced as: an Odoo product of the same name or an olahan recipe (automatic), or back
 * office's choice. Unmatched names get the closest product name as a suggestion. Only stored in the app.
 */
class RecipeIngredientController extends Controller
{
    public function index(RecipeCosting $costing): Response
    {
        Gate::authorize('decide-submissions');
        $recipes = Recipe::with(['lines', 'outlet:id,name,odoo_company_id'])->get();
        $books = [];
        $names = [];
        foreach ($recipes as $recipe) {
            $scope = $recipe->outlet_id ?? 'pusat';
            $books[$scope] ??= $costing->book($recipe->outlet);
            foreach ($recipe->lines as $line) {
                $key = Names::key($line->name);
                $names[$key] ??= ['key' => $key, 'label' => $line->name, 'recipes' => [], 'outlets' => [], 'units' => [], 'scopes' => []];
                $names[$key]['recipes'][$recipe->id] = true;
                $names[$key]['outlets'][$recipe->outlet?->name ?? 'Dapur pusat'] = true;
                $names[$key]['scopes'][$scope] = $line->name;
                if ($unit = Units::normalize($line->unit)) {
                    $names[$key]['units'][$unit] = true;
                }
            }
        }
        $products = Product::where('active', true)->orderBy('name')->get(['id', 'name', 'uom']);
        $matches = RecipeIngredient::with(['product:id,name,uom', 'updatedBy:id,name'])->get()->keyBy('name_key');

        $list = [];
        foreach ($names as $key => $n) {
            $set = $matches->get($key);
            $match = null;
            foreach ($n['scopes'] as $scope => $name) {
                [$source, $target] = $books[$scope]->resolve($name, null, array_key_first($n['units']));
                if ($source !== 'missing') {
                    $match = ['type' => $source, 'id' => $target?->id, 'name' => $target?->name,
                        'unit' => $source === 'product' ? Units::label(Units::normalize($target->uom)) : null];
                    break;
                }
            }
            $list[] = [
                'key' => $key,
                'label' => $n['label'],
                'recipes' => count($n['recipes']),
                'outlets' => array_keys($n['outlets']),
                'units' => array_map([Units::class, 'label'], array_keys($n['units'])),
                'match' => $match,
                'set' => $set ? ['by' => $set->updatedBy?->name, 'at' => $set->updated_at?->setTimezone(config('app.display_timezone'))->format('d/m/Y H.i'),
                    'factor' => $set->factor, 'factor_unit' => $set->factor_unit] : null,
                'suggestion' => $match ? null : $this->suggest($key, $products),
            ];
        }
        usort($list, fn ($a, $b) => [$a['match'] !== null, -$a['recipes'], $a['key']] <=> [$b['match'] !== null, -$b['recipes'], $b['key']]);

        return Inertia::render('resep/Bahan', [
            'ingredients' => $list,
            'products' => $products->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'unit' => Units::label(Units::normalize($p->uom))]),
            'olahan' => $recipes->whereIn('kind', ['olahan', 'produksi'])->pluck('name')->unique()->sort()->values(),
            'units' => array_combine(Units::CHOICES, array_map([Units::class, 'label'], Units::CHOICES)),
        ]);
    }

    /** Matches an ingredient name to a product, an olahan, or nothing costed; nothing puts it back on automatic. */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('decide-submissions');
        $data = $request->validate([
            'key' => ['required', 'string', 'max:160'],
            'product_id' => ['nullable', 'integer'],
            'recipe' => ['nullable', 'string', 'max:255'],
            'ignored' => ['nullable', 'boolean'],
            'factor' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'factor_unit' => ['nullable', 'required_with:factor', 'string', 'max:20'],
        ]);
        $key = Names::key($data['key']);
        if (! $this->usedKeys()->contains($key)) {
            throw ValidationException::withMessages(['key' => 'Bahan ini tidak dipakai resep mana pun.']);
        }
        // A product id from the browser counts only when it is one of the tenant's products.
        if (! empty($data['product_id']) && ! Product::whereKey($data['product_id'])->exists()) {
            throw ValidationException::withMessages(['product_id' => 'Produk ini tidak ditemukan.']);
        }
        $recipeKey = ! empty($data['recipe']) ? Names::key($data['recipe']) : null;
        if ($recipeKey && ! Recipe::pluck('name')->contains(fn ($n) => Names::key($n) === $recipeKey)) {
            throw ValidationException::withMessages(['recipe' => 'Olahan ini tidak ada di resep.']);
        }

        $values = match (true) {
            (bool) ($data['ignored'] ?? false) => ['ignored' => true, 'product_id' => null, 'recipe_key' => null, 'factor' => null, 'factor_unit' => null],
            ! empty($data['product_id']) => ['ignored' => false, 'product_id' => (int) $data['product_id'], 'recipe_key' => null,
                'factor' => $data['factor'] ?? null, 'factor_unit' => isset($data['factor']) ? Units::normalize($data['factor_unit']) : null],
            $recipeKey !== null => ['ignored' => false, 'product_id' => null, 'recipe_key' => $recipeKey, 'factor' => null, 'factor_unit' => null],
            default => null,
        };
        if ($values === null) {
            RecipeIngredient::where('name_key', $key)->delete();
        } else {
            RecipeIngredient::updateOrCreate(['name_key' => $key], $values + ['updated_by' => $request->user()->id]);
        }

        return back()->with('success', 'Pencocokan bahan disimpan.');
    }

    /** @return Collection<int, string> */
    private function usedKeys(): Collection
    {
        return Recipe::with('lines:id,recipe_id,name')->get()->flatMap(fn (Recipe $r) => $r->lines->map(fn ($l) => Names::key($l->name)))->unique();
    }

    /** The product whose name is closest to an unmatched ingredient name (sharing a word), when close enough. */
    private function suggest(string $key, Collection $products): ?array
    {
        $words = array_filter(explode(' ', Names::base($key)), fn ($w) => strlen($w) >= 3 && ! is_numeric($w));
        if (! $words) {
            return null;
        }
        $best = null;
        $bestScore = 70.0;
        foreach ($products as $product) {
            $productKey = Names::key($product->name);
            if (! array_filter($words, fn ($w) => str_contains(" {$productKey} ", " {$w} "))) {
                continue;
            }
            similar_text($key, $productKey, $score);
            if ($score > $bestScore) {
                [$best, $bestScore] = [$product, $score];
            }
        }

        return $best ? ['id' => $best->id, 'name' => $best->name] : null;
    }
}
