<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Ordering\CashierRecap;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The cashier's recap (Rekap kasir): confirmed QR orders the cashier copies by hand into a cashier not on Odoo 20 yet,
 * per table, until marked entered (App\Ordering\CashierRecap). Any signed-in staff member of the device's outlet may
 * open it; a cashier device (Device kind cashier) opens on it.
 */
class CashierRecapController extends Controller
{
    public function __construct(private CashierRecap $recap) {}

    public function index(Request $request): Response
    {
        $outlet = $request->attributes->get('device')->outlet;

        return Inertia::render('staf/Kasir', [
            'outlet' => $outlet->name,
            'staff' => $request->attributes->get('staff')->name,
            'manual' => ! $outlet->billsToOdoo(),
            'tables' => fn () => $this->recap->tables($outlet),
            'entered' => fn () => $this->recap->entered($outlet)['orders'],
            'today' => fn () => $this->recap->entered($outlet)['today'],
        ]);
    }

    /** The cashier marks dishes entered at their cashier, or cancelled portions removed from it. */
    public function record(Request $request): RedirectResponse
    {
        $entries = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'integer', 'min:0', 'max:50'],
        ])['lines'];

        $notice = $this->recap->record($request->attributes->get('device')->outlet, $request->attributes->get('staff'), $entries);

        return back()->with('notice', $notice);
    }
}
