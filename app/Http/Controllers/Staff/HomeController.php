<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\ExpectedReceipt;
use App\Models\GuestOrder;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Submission;
use App\Ordering\CashierRecap;
use App\Ordering\ServeDishes;
use App\Shifts\OutletShifts;
use App\Staff\SubmissionSummary;
use App\Submissions\SubmissionType;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function __invoke(Request $request, CashierRecap $recap, OutletShifts $shifts): Response
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');

        $open = ExpectedReceipt::openFor($device->outlet_id)->orderBy('scheduled_at')->orderBy('id');

        return Inertia::render('staf/Home', [
            'device' => ['name' => $device->name, 'kind' => $device->kind, 'outlet' => $device->outlet->name],
            'staff' => ['name' => $staff->name, 'role' => $staff->role],
            // The outlet's manager keeps the tables (and the menu) from here.
            'canManage' => $staff->isManager(),
            // The outlet's shift: open since when and by whom (null: not open); its manager opens and closes it.
            'shift' => $shifts->status($device->outlet),
            'receipts' => ['open' => (clone $open)->count(), 'next' => $open->value('supplier')],
            'guestOrders' => [
                'open' => (bool) $device->outlet->qr_ordering,
                'waiting' => GuestOrder::where('outlet_id', $device->outlet_id)->where('status', GuestOrder::WAITING)->count(),
            ],
            // Dishes out of the kitchen and bar waiting for a waiter to take them to the table.
            'ready' => [
                'open' => (bool) $device->outlet->qr_ordering,
                'dishes' => (int) ServeDishes::waiting($device->outlet)->sum('qty'),
            ],
            // While the outlet's cashier copies QR orders by hand (or still has some to copy): the cashier's recap.
            'cashier' => (function () use ($device, $recap) {
                $tables = $recap->waitingTables($device->outlet);

                return ['open' => ($device->outlet->qr_ordering && ! $device->outlet->billsToOdoo()) || $tables > 0, 'tables' => $tables];
            })(),
            // Kitchen and bar tickets: the page that prints them, from any staff device near the kitchen.
            'printer' => (bool) $device->outlet->kitchen_tickets,
            // Screens of the stations the outlet's menu uses (kitchen and bar always).
            'stations' => collect(MenuCategory::STATIONS)
                ->filter(fn ($s) => in_array($s, ['dapur', 'bar'], true) || MenuItem::where('outlet_id', $device->outlet_id)->where('active', true)
                    ->whereHas('category', fn ($q) => $q->where('station', $s))->exists())
                ->map(fn ($s) => ['key' => $s, 'label' => MenuCategory::STATION_LABELS[$s]])->values(),
            'recent' => Submission::with('staffMember:id,name')
                ->where('outlet_id', $device->outlet_id)
                // Table bills follow every dish served; they show on the Siap saji screen, not here.
                ->whereNotIn('type', [SubmissionType::TableBill, SubmissionType::TableBillVoid, SubmissionType::TableMove])
                ->where('created_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc())
                ->latest()
                ->limit(10)
                ->get()
                ->map(fn ($s) => SubmissionSummary::for($s)),
        ]);
    }
}
