<?php

namespace App\Http\Controllers;

use App\Models\DiningTable;
use App\Models\Outlet;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office: each outlet's tables (copied from Odoo by SyncMenu) with the QR sticker guests scan. Tables are
 * added or removed in Odoo; here back office prints stickers and replaces a code when a sticker must stop working.
 */
class DiningTableController extends Controller
{
    public function index(Request $request, CurrentTenant $tenant): Response
    {
        $outlets = Outlet::orderBy('name')->get(['id', 'name', 'odoo_pos_config_id']);
        $outlet = MenuController::pick($outlets, $request);

        return Inertia::render('meja/Index', [
            'outlets' => $outlets->map->only('id', 'name')->values(),
            'outlet' => $outlet?->only('id', 'name'),
            'tables' => $outlet ? DiningTable::where('outlet_id', $outlet->id)->orderBy('floor_name')->orderBy('number')->get()
                ->map(fn (DiningTable $t) => [
                    'id' => $t->id,
                    'label' => $t->label(),
                    'number' => $t->number,
                    'floor_name' => $t->floor_name,
                    'seats' => $t->seats,
                    'active' => $t->active,
                    'qr_url' => $t->qrUrl(),
                ]) : [],
            'lastSync' => MenuController::lastSync($tenant),
            'canManage' => Gate::allows('manage-menu'),
        ]);
    }

    /** A sheet of QR cards, one per table in use, to print and stick on the tables. */
    public function print(Request $request): Response
    {
        Gate::authorize('manage-menu');
        $outlets = Outlet::orderBy('name')->get(['id', 'name', 'brand', 'odoo_pos_config_id']);
        $outlet = MenuController::pick($outlets, $request);

        return Inertia::render('meja/Cetak', [
            'outlet' => $outlet?->only('id', 'name', 'brand'),
            'tables' => $outlet ? DiningTable::where('outlet_id', $outlet->id)->where('active', true)->orderBy('floor_name')->orderBy('number')->get()
                ->map(fn (DiningTable $t) => ['id' => $t->id, 'label' => $t->label(), 'floor_name' => $t->floor_name, 'qr_url' => $t->qrUrl()]) : [],
        ]);
    }

    /** The old sticker stops working at once; the table keeps its Odoo link. */
    public function regenerate(DiningTable $diningTable): RedirectResponse
    {
        Gate::authorize('manage-menu');

        $diningTable->update(['qr_code' => DiningTable::newQrCode()]);

        return back()->with('notice', "Kode QR {$diningTable->label()} diganti. Cetak dan tempel stiker baru; stiker lama tidak berlaku lagi.");
    }
}
