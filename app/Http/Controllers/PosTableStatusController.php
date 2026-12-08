<?php

namespace App\Http\Controllers;

use App\Models\Outlet;
use App\Ordering\TableStatus;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;

/**
 * Table statuses for the outlet's Odoo cashier (resto_bridge polls it from the POS screen, another origin). The
 * secret in the address is the only thing the cashier sends, so the outlet and tenant come from it; only Odoo table
 * ids, numbers and statuses go out, never guest details.
 */
class PosTableStatusController extends Controller
{
    public function __invoke(string $token, CurrentTenant $tenant, TableStatus $status): JsonResponse
    {
        $outlet = Outlet::withoutTenancy()->where('pos_screen_token', $token)->first();
        abort_unless($outlet, 404);

        $tables = $tenant->run($outlet->tenant_id, fn () => $status->forOutlet(Outlet::findOrFail($outlet->id)));

        return response()->json(['tables' => (object) $tables])
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Cache-Control', 'no-store');
    }
}
