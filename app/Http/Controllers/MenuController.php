<?php

namespace App\Http\Controllers;

use App\Jobs\SyncMenuForTenant;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Odoo\Sync\SyncMenu;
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
 * category, the kitchen or the bar. Prices, options and the menu itself are changed in Odoo, never here.
 */
class MenuController extends Controller
{
    public function index(Request $request, CurrentTenant $tenant): Response
    {
        $outlets = Outlet::orderBy('name')->get(['id', 'name', 'odoo_pos_config_id', 'pos_tax_included']);
        $outlet = self::pick($outlets, $request);
        $items = $outlet
            ? MenuItem::where('outlet_id', $outlet->id)->orderByDesc('active')->orderBy('sequence')->orderBy('id')->get()->groupBy('menu_category_id')
            : collect();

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
                    'items' => ($items[$c->id] ?? collect())->map(fn (MenuItem $i) => [
                        'id' => $i->id,
                        'name' => $i->name,
                        'display_price' => Money::clean($i->display_price),
                        'active' => $i->active,
                        'options' => array_map(fn ($o) => [
                            'name' => $o['name'],
                            'values' => array_map(fn ($v) => ['name' => $v['name'], 'extra' => $v['display_extra']], $o['values']),
                        ], $i->options),
                    ])->values(),
                ]),
            'lastSync' => self::lastSync($tenant),
            'canManage' => Gate::allows('manage-menu'),
        ]);
    }

    public function station(Request $request, MenuCategory $menuCategory): RedirectResponse
    {
        Gate::authorize('manage-menu');
        $data = $request->validate(['station' => ['required', Rule::in(MenuCategory::STATIONS)]]);

        $menuCategory->update(['station' => $data['station'], 'station_set_by_user' => true]);

        return back()->with('notice', "{$menuCategory->name} sekarang tampil di layar {$data['station']}.");
    }

    public function sync(CurrentTenant $tenant): RedirectResponse
    {
        Gate::authorize('manage-menu');

        SyncMenuForTenant::dispatch($tenant->id());

        return back()->with('notice', 'Sinkron menu dan meja dari Odoo sedang berjalan. Muat ulang halaman sebentar lagi.');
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
