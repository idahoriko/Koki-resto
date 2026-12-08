<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\ManagesOutlet;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Ordering\MenuEditor;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Kelola menu" for the outlet's manager (staff role lead), with the rules of MenuEditor: "kosong" and a new name,
 * description, category or choices apply at once; a new dish, a new price or extra price, and removing a dish wait for
 * back office approval.
 */
class MenuManageController extends Controller
{
    use ManagesOutlet;

    public function __construct(private MenuEditor $editor) {}

    public function index(Request $request): Response
    {
        $staff = $this->manager($request);
        $outlet = $this->outlet($request);
        $items = $this->editor->items($outlet)->orderBy('sequence')->orderBy('id')->get()->groupBy('menu_category_id');
        $open = $this->editor->openChanges($outlet);
        $categories = $this->editor->categories();
        $choices = $this->editor->options();

        return Inertia::render('staf/KelolaMenu', [
            'outlet' => $outlet->name,
            'staff' => $staff->name,
            'ready' => (bool) $outlet->odoo_pos_config_id,
            'taxIncluded' => (bool) $outlet->pos_tax_included,
            'maxPrice' => MenuEditor::MAX_PRICE,
            'choices' => $categories->map->only('id', 'name')->values(),
            'library' => $choices->forPage(),
            'categories' => $categories->filter(fn (MenuCategory $c) => $items->has($c->id))->map(fn (MenuCategory $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'items' => $items[$c->id]->map(fn (MenuItem $i) => [
                    'id' => $i->id,
                    'name' => $i->name,
                    'description' => $i->description,
                    'category_id' => $i->menu_category_id,
                    'price' => Money::clean($i->display_price),
                    'status' => MenuEditor::status($i),
                    'options' => array_column($i->options ?? [], 'name'),
                    ...$choices->forItem($i),
                    'pending' => MenuEditor::pending($open->get($i->id), forBackOffice: false),
                ])->values(),
            ])->values(),
            'changes' => $this->editor->recentChanges($outlet),
        ]);
    }

    public function unavailable(Request $request, int $item): RedirectResponse
    {
        $by = $this->changedBy($request);
        $on = $request->validate(['kosong' => ['required', 'boolean']])['kosong'];

        return back()->with('notice', $this->editor->unavailable($this->find($request, $item), (bool) $on, $by));
    }

    public function store(Request $request): RedirectResponse
    {
        $by = $this->changedBy($request);

        return back()->with('notice', $this->editor->create($this->outlet($request), $this->editor->validated($request, withLike: true), $by));
    }

    public function update(Request $request, int $item): RedirectResponse
    {
        $by = $this->changedBy($request);
        $item = $this->find($request, $item);

        return back()->with('notice', $this->editor->update($item, $this->editor->validated($request), $by));
    }

    public function archive(Request $request, int $item): RedirectResponse
    {
        $by = $this->changedBy($request);
        $item = $this->find($request, $item);
        $ref = $request->validate(['client_ref' => ['required', 'uuid']])['client_ref'];

        return back()->with('notice', $this->editor->archive($item, $ref, $by));
    }

    /** A dish on sale at the device's outlet: another outlet's, or another tenant's, is not found. */
    private function find(Request $request, int $id): MenuItem
    {
        return $this->editor->items($this->outlet($request))->findOrFail($id);
    }
}
