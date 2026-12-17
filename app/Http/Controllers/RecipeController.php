<?php

namespace App\Http\Controllers;

use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Recipe;
use App\Recipes\RecipeBook;
use App\Recipes\RecipeCosting;
use App\Recipes\Units;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office "Resep & food cost" (finance stage L3): the standard recipes of an outlet or the central kitchen with
 * their HPP from Odoo ingredient costs, the menu price, and food cost %. Back office links a recipe to its menu and
 * choices, sets its yield, kind, and version. Recipes are imported with `php artisan koki:impor-resep`.
 */
class RecipeController extends Controller
{
    public function index(Request $request, RecipeCosting $costing): Response
    {
        Gate::authorize('decide-submissions');
        $outlets = Outlet::orderBy('name')->get(['id', 'name', 'odoo_company_id']);
        // Keyed by outlet id, '' for the central kitchen (a null key is deprecated in PHP 8.5).
        $counts = Recipe::selectRaw('outlet_id, count(*) as n')->groupBy('outlet_id')->get()
            ->mapWithKeys(fn ($r) => [(string) ($r->outlet_id ?? '') => (int) $r->n]);
        $scope = (string) $request->query('outlet', '');
        if ($scope === '') {
            $first = $outlets->first(fn (Outlet $o) => ($counts[$o->id] ?? 0) > 0);
            $scope = $first ? (string) $first->id : (($counts[''] ?? 0) > 0 ? 'pusat' : (string) ($outlets->first()?->id ?? 'pusat'));
        }
        $outlet = $scope === 'pusat' ? null : Outlet::findOrFail((int) $scope);
        $book = $costing->book($outlet);

        $rows = $book->recipes->map(fn (Recipe $r) => $this->row($r, $book))->values();
        $active = $rows->where('active', true);
        $priced = $active->where('complete', true)->whereNotNull('food_cost_pct');

        return Inertia::render('resep/Index', [
            'outlets' => $outlets->map(fn (Outlet $o) => ['id' => $o->id, 'name' => $o->name, 'recipes' => (int) ($counts[$o->id] ?? 0)]),
            'centralKitchen' => (int) ($counts[''] ?? 0),
            'scope' => $outlet ? (string) $outlet->id : 'pusat',
            'scopeName' => $outlet?->name ?? 'Dapur pusat',
            'summary' => [
                'recipes' => $active->count(),
                'complete' => $active->where('complete', true)->count(),
                'average_food_cost' => $priced->isNotEmpty() ? round($priced->avg('food_cost_pct'), 1) : null,
                'unmatched' => count($book->unmatched()),
            ],
            'recipes' => $rows,
            'kinds' => Recipe::KINDS,
        ]);
    }

    public function show(Recipe $recipe, RecipeCosting $costing): Response
    {
        Gate::authorize('decide-submissions');
        $recipe->load(['outlet:id,name', 'reviewedBy:id,name']);
        $book = $costing->book($recipe->outlet);

        return Inertia::render('resep/Show', [
            'recipe' => [
                ...$recipe->only(['id', 'name', 'sheet', 'variant', 'note', 'kind', 'active', 'yield_unit', 'menu_item_id', 'source_file']),
                'yield_qty' => $recipe->yield_qty !== null ? (float) $recipe->yield_qty : null,
                'menu_options' => array_map('intval', $recipe->menu_options ?? []),
                'outlet' => $recipe->outlet?->only(['id', 'name']),
                'reviewed' => $recipe->reviewed_at ? $recipe->reviewedBy?->name.', '.$recipe->reviewed_at->setTimezone(config('app.display_timezone'))->format('d/m/Y H.i') : null,
                'cost' => $book->cost($book->recipes->firstWhere('id', $recipe->id) ?? $recipe),
            ],
            'menuItems' => $recipe->outlet_id ? MenuItem::where('outlet_id', $recipe->outlet_id)->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'price', 'options'])->map(fn (MenuItem $m) => [
                    'id' => $m->id, 'name' => $m->name, 'price' => (float) $m->price,
                    'options' => collect($m->options ?? [])->reject(fn ($g) => ($g['display_type'] ?? null) === 'multi')->values(),
                ]) : [],
            'kinds' => $recipe->outlet_id ? array_diff_key(Recipe::KINDS, ['produksi' => 1]) : ['produksi' => Recipe::KINDS['produksi']],
            'units' => array_combine(Units::CHOICES, array_map([Units::class, 'label'], Units::CHOICES)),
        ]);
    }

    /** Back office's menu, choices, kind, version, and yield for a recipe; importing again keeps them. */
    public function update(Request $request, Recipe $recipe): RedirectResponse
    {
        Gate::authorize('decide-submissions');
        $kinds = $recipe->outlet_id ? ['menu', 'olahan'] : ['produksi'];
        $data = $request->validate([
            'kind' => ['required', Rule::in($kinds)],
            'active' => ['required', 'boolean'],
            'menu_item_id' => ['nullable', 'integer'],
            'menu_options' => ['nullable', 'array'],
            'menu_options.*' => ['integer'],
            'yield_qty' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'yield_unit' => ['nullable', 'required_with:yield_qty', Rule::in(Units::CHOICES)],
        ]);

        $menu = null;
        if (! empty($data['menu_item_id'])) {
            // A menu id from the browser counts only when it is a menu of the recipe's own outlet.
            $menu = $recipe->outlet_id ? MenuItem::where('outlet_id', $recipe->outlet_id)->whereKey($data['menu_item_id'])->first() : null;
            if (! $menu) {
                throw ValidationException::withMessages(['menu_item_id' => 'Menu ini bukan menu outlet resep ini.']);
            }
        }
        $options = array_values(array_unique(array_map('intval', $data['menu_options'] ?? [])));
        $known = collect($menu?->options ?? [])->flatMap(fn ($g) => array_column($g['values'] ?? [], 'id'))->map(fn ($id) => (int) $id);
        if (array_diff($options, $known->all())) {
            throw ValidationException::withMessages(['menu_options' => 'Pilihan ini tidak ada di menu yang dipilih.']);
        }

        $recipe->update([
            'kind' => $data['kind'],
            'active' => (bool) $data['active'],
            'menu_item_id' => $menu?->id,
            'menu_options' => $options ?: null,
            'yield_qty' => $data['yield_qty'] ?? null,
            'yield_unit' => isset($data['yield_qty']) ? $data['yield_unit'] : null,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return back()->with('success', 'Resep disimpan.');
    }

    private function row(Recipe $recipe, RecipeBook $book): array
    {
        $cost = $book->cost($recipe);

        return [
            'id' => $recipe->id,
            'name' => $recipe->name,
            'sheet' => $recipe->sheet,
            'variant' => $recipe->variant,
            'kind' => $recipe->kind,
            'active' => $recipe->active,
            'menu' => $recipe->menuItem?->name,
            'hpp' => $cost['total'],
            'per_unit' => $cost['per_unit'],
            'yield' => $cost['yield_label'],
            'yield_estimated' => $cost['yield_estimated'],
            'price' => $cost['price'],
            'food_cost_pct' => $cost['food_cost_pct'],
            'complete' => $cost['complete'],
            'issues' => $cost['issues'],
            'warnings' => count($cost['warnings']),
            'output' => $cost['output'],
        ];
    }
}
