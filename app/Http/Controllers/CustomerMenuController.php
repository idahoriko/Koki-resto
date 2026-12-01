<?php

namespace App\Http\Controllers;

use App\Models\DiningTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a guest sees after scanning the QR on a table: the menu of that table's outlet. No account; the code in the
 * QR is the only thing that identifies the table, so the tenant and outlet always come from the table.
 */
class CustomerMenuController extends Controller
{
    public function show(Request $request, string $code, CurrentTenant $tenant): Response
    {
        // Lookup crosses tenants on purpose: the code is the only thing that identifies the table.
        $table = DiningTable::withoutTenancy()->where('qr_code', $code)->where('active', true)->first();
        if (! $table) {
            return Inertia::render('pesan/TidakDitemukan')->toResponse($request)->setStatusCode(404);
        }

        $tenant->set($table->tenant_id);
        $outlet = $table->outlet;
        $items = MenuItem::where('outlet_id', $outlet->id)->where('active', true)->orderBy('sequence')->get()->groupBy('menu_category_id');

        return Inertia::render('pesan/Menu', [
            'outlet' => ['name' => $outlet->name, 'brand' => $outlet->brand, 'tax_included' => (bool) $outlet->pos_tax_included],
            'table' => $table->label(),
            'categories' => MenuCategory::whereIn('id', $items->keys())->where('active', true)->orderBy('sequence')->orderBy('name')->get()
                ->map(fn (MenuCategory $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'items' => $items[$c->id]->map(fn (MenuItem $i) => [
                        'id' => $i->id,
                        'name' => $i->name,
                        'price' => Money::clean($i->display_price),
                        'options' => array_map(fn ($o) => [
                            'name' => $o['name'],
                            'multiple' => $o['display_type'] === 'multi',
                            'values' => array_map(fn ($v) => ['id' => $v['id'], 'name' => $v['name'], 'extra' => $v['display_extra']], $o['values']),
                        ], $i->options),
                    ])->values(),
                ]),
        ])->toResponse($request);
    }
}
