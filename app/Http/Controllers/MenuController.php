<?php

namespace App\Http\Controllers;

use App\Jobs\SyncMenuForTenant;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Odoo\Sync\SyncMenu;
use App\Ordering\CategoryPhotos;
use App\Ordering\ChangedBy;
use App\Ordering\MenuEditor;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office: the menu each outlet's Odoo restaurant cashier sells (SyncMenu) and which screen prepares each POS
 * category, the kitchen or the bar. Back office (gate manage-menu) keeps the menu here with the rules of MenuEditor:
 * as the approver of the outlet manager's new dishes, prices and removals, its own changes go to the cashier at once.
 * A dish's choices are picked from the shared list (MenuOptionController, the Pilihan menu page).
 */
class MenuController extends Controller
{
    public function __construct(private MenuEditor $editor) {}

    public function index(Request $request, CurrentTenant $tenant): Response
    {
        $outlets = Outlet::orderBy('name')->get(['id', 'name', 'odoo_pos_config_id', 'pos_tax_included']);
        $outlet = self::pick($outlets, $request);
        $items = $outlet
            ? MenuItem::where('outlet_id', $outlet->id)->orderByDesc('active')->orderBy('sequence')->orderBy('id')->get()->groupBy('menu_category_id')
            : collect();
        $open = $outlet ? $this->editor->openChanges($outlet) : collect();
        $choices = $this->editor->options();

        return Inertia::render('menu/Index', [
            'outlets' => $outlets->map->only('id', 'name')->values(),
            'outlet' => $outlet ? [
                'id' => $outlet->id,
                'name' => $outlet->name,
                'linked' => (bool) $outlet->odoo_pos_config_id,
                'tax_included' => (bool) $outlet->pos_tax_included,
            ] : null,
            'categories' => MenuCategory::where('active', true)->orderBy('sequence')->orderBy('name')->get()
                ->map(fn (MenuCategory $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'station' => $c->station,
                    'photos' => CategoryPhotos::forOffice($c),
                    'items' => ($items[$c->id] ?? collect())->map(fn (MenuItem $i) => [
                        'id' => $i->id,
                        'name' => $i->name,
                        'description' => $i->description,
                        'category_id' => $i->menu_category_id,
                        'display_price' => Money::clean($i->display_price),
                        'active' => $i->active,
                        'status' => MenuEditor::status($i),
                        'pending' => MenuEditor::pending($open->get($i->id), forBackOffice: true),
                        'options' => array_map(fn ($o) => [
                            'name' => $o['name'],
                            'values' => array_map(fn ($v) => ['name' => $v['name'], 'extra' => $v['display_extra']], $o['values']),
                        ], $i->options),
                        ...$choices->forItem($i),
                    ])->values(),
                ]),
            'library' => $choices->forPage(),
            'lastSync' => self::lastSync($tenant),
            'canManage' => Gate::allows('manage-menu'),
            'maxPrice' => MenuEditor::MAX_PRICE,
            'changes' => $outlet ? $this->editor->recentChanges($outlet) : [],
        ]);
    }

    /** Unavailable until reopened, or available again. Only in the app; the Odoo cashier still lists the dish. */
    public function unavailable(Request $request, MenuItem $menuItem): RedirectResponse
    {
        $by = $this->changedBy($request);
        $on = $request->validate(['kosong' => ['required', 'boolean']])['kosong'];

        return back()->with('notice', $this->editor->unavailable($this->onSale($menuItem), (bool) $on, $by));
    }

    public function store(Request $request, Outlet $outlet): RedirectResponse
    {
        $by = $this->changedBy($request);

        return back()->with('notice', $this->editor->create($outlet, $this->editor->validated($request, withLike: true), $by));
    }

    public function update(Request $request, MenuItem $menuItem): RedirectResponse
    {
        $by = $this->changedBy($request);

        return back()->with('notice', $this->editor->update($this->onSale($menuItem), $this->editor->validated($request), $by));
    }

    public function archive(Request $request, MenuItem $menuItem): RedirectResponse
    {
        $by = $this->changedBy($request);
        $ref = $request->validate(['client_ref' => ['required', 'uuid']])['client_ref'];

        return back()->with('notice', $this->editor->archive($this->onSale($menuItem), $ref, $by));
    }

    public function station(Request $request, MenuCategory $menuCategory): RedirectResponse
    {
        Gate::authorize('manage-menu');
        $data = $request->validate(['station' => ['required', Rule::in(MenuCategory::STATIONS)]]);

        $menuCategory->update(['station' => $data['station'], 'station_set_by_user' => true]);

        return back()->with('notice', "{$menuCategory->name} sekarang tampil di layar ".mb_strtolower(MenuCategory::STATION_LABELS[$data['station']]).'.');
    }

    public function sync(CurrentTenant $tenant): RedirectResponse
    {
        Gate::authorize('manage-menu');

        SyncMenuForTenant::dispatch($tenant->id());

        return back()->with('notice', 'Sinkron menu dan meja dari Odoo sedang berjalan. Muat ulang halaman sebentar lagi.');
    }

    private function changedBy(Request $request): ChangedBy
    {
        Gate::authorize('manage-menu');

        return ChangedBy::backOffice($request->user());
    }

    /** A dish still sold by the cashier; one gone from Odoo is only listed. */
    private function onSale(MenuItem $item): MenuItem
    {
        abort_unless($item->active, 404);

        return $item;
    }

    /** The outlet asked for in ?outlet=, if it is one of the tenant's; else the first with a restaurant cashier. */
    public static function pick(Collection $outlets, Request $request): ?Outlet
    {
        return $outlets->firstWhere('id', $request->integer('outlet'))
            ?? $outlets->first(fn (Outlet $o) => $o->odoo_pos_config_id !== null)
            ?? $outlets->first();
    }

    /** @return array{at: string, warnings: list<string>}|null */
    public static function lastSync(CurrentTenant $tenant): ?array
    {
        $last = $tenant->has() ? SyncMenu::lastResult($tenant->id()) : null;

        return $last ? [
            'at' => Carbon::parse($last['at'])->timezone(config('app.display_timezone'))->format('d/m H.i'),
            'warnings' => $last['warnings'],
        ] : null;
    }
}
