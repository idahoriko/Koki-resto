<?php

namespace App\Http\Controllers;

use App\Models\DiningTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Ordering\CategoryPhotos;
use App\Ordering\ChannelPrices;
use App\Support\BrandTheme;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a guest sees after scanning the QR on a table: the menu of that table's outlet, and an order form when the
 * outlet takes orders from the table. No account; the code in the QR is the only thing that identifies the table,
 * so the tenant and outlet always come from the table.
 */
class CustomerMenuController extends Controller
{
    public function show(Request $request, string $code, CurrentTenant $tenant): Response
    {
        $table = DiningTable::fromQrCode($code);
        if (! $table) {
            return self::notFound($request);
        }

        $tenant->set($table->tenant_id);
        $outlet = $table->outlet;
        $dishes = ChannelPrices::apply(MenuItem::where('outlet_id', $outlet->id)->where('active', true)->orderBy('sequence')->orderBy('id')->get(), $table->channel)->values();
        $items = $dishes->groupBy('menu_category_id');

        return Inertia::render('pesan/Menu', [
            'outlet' => self::outlet($outlet),
            'table' => $table->label(),
            'code' => $table->qr_code,
            // An ojol QR: staff enter the platform's order (its number instead of the guest's name and phone).
            'channel' => $table->channel ? $table->label() : null,
            'ordering' => (bool) $outlet->qr_ordering,
            // The order asks for the phone's location; the outlet's own stays on the server.
            'nearby' => $outlet->checksOrderLocation(),
            'categories' => MenuCategory::whereIn('id', $items->keys())->where('active', true)->orderBy('sequence')->orderBy('name')->get()
                ->map(fn (MenuCategory $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    // The e-menu layout: a featured photo with the dish's name on a ribbon, a story box, a small photo.
                    ...CategoryPhotos::forGuest($c, $items[$c->id]->toBase()->concat($dishes)),
                    'items' => $items[$c->id]->map(fn (MenuItem $i) => [
                        'id' => $i->id,
                        'name' => $i->name,
                        'description' => $i->description,
                        'price' => Money::clean($i->display_price),
                        'sold_out' => $i->isSoldOut(),
                        'options' => array_map(fn ($o) => [
                            'name' => $o['name'],
                            'multiple' => $o['display_type'] === 'multi',
                            'values' => array_map(fn ($v) => ['id' => $v['id'], 'name' => $v['name'], 'extra' => $v['display_extra']], $o['values']),
                        ], $i->options),
                    ])->values(),
                ]),
        ])->toResponse($request);
    }

    /** @return array{name: string, brand: ?string, theme: string, tax_included: bool} */
    public static function outlet(Outlet $outlet): array
    {
        return [
            'name' => $outlet->name,
            'brand' => $outlet->brand,
            'theme' => BrandTheme::for($outlet->brand),
            'tax_included' => (bool) $outlet->pos_tax_included,
        ];
    }

    /** A friendly page that tells nothing about tenants or tables. */
    public static function notFound(Request $request, ?string $message = null): Response
    {
        return Inertia::render('pesan/TidakDitemukan', array_filter(['message' => $message]))->toResponse($request)->setStatusCode(404);
    }
}
