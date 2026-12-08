<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\StaffMember;
use App\Ordering\CancelGuestOrder;
use App\Ordering\DecideGuestOrder;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The service station (POS phase P3): guest orders from the QR of the device's outlet wait here until staff check
 * them with the guest at the table and confirm or refuse them; only confirmed orders go on to the kitchen. Staff also
 * mark dishes sold out for the rest of the day. Outlet and staff always come from the device and its PIN session.
 */
class GuestOrderController extends Controller
{
    public const REJECT_REASONS = ['Tamu tidak ada di meja', 'Salah meja', 'Pesanan dobel', 'Menu habis', 'Dibatalkan tamu'];

    public function index(Request $request): Response
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');
        $tz = config('app.display_timezone');

        $menu = MenuItem::where('outlet_id', $device->outlet_id)->where('active', true)->orderBy('sequence')->orderBy('id')->get()->groupBy('menu_category_id');

        return Inertia::render('staf/Pesanan', [
            'outlet' => $device->outlet->name,
            'staff' => $staff->name,
            'ordering' => (bool) $device->outlet->qr_ordering,
            'reasons' => self::REJECT_REASONS,
            'voidReasons' => CancelGuestOrder::CASHIER_REASONS,
            // Whose PIN approves cancelling a dish already on the bill.
            'managers' => StaffMember::where('outlet_id', $device->outlet_id)->where('role', CancelGuestOrder::MANAGER_ROLE)
                ->where('active', true)->orderBy('name')->get(['id', 'name']),
            'waiting' => fn () => GuestOrder::with(['lines', 'table'])
                ->where('outlet_id', $device->outlet_id)->where('status', GuestOrder::WAITING)
                ->orderBy('created_at')->orderBy('id')->limit(50)->get()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'table' => $o->table->label(),
                    'placed_at' => $o->created_at->toIso8601String(),
                    'time' => $o->created_at->timezone($tz)->format('H.i'),
                    'total' => Money::clean($o->total),
                    'lines' => $o->lines->map(fn (GuestOrderLine $l) => [
                        'id' => $l->id,
                        'name' => $l->name,
                        'qty' => $l->qty,
                        'options' => array_map(fn ($opt) => $opt['value'], $l->options),
                        'note' => $l->note,
                        'unit' => Money::clean($l->display_price),
                    ]),
                ]),
            'recent' => fn () => GuestOrder::with(['lines', 'table', 'decidedBy', 'cancellations'])
                ->where('outlet_id', $device->outlet_id)->whereIn('status', [GuestOrder::CONFIRMED, GuestOrder::REJECTED, GuestOrder::CANCELLED])
                ->where('decided_at', '>=', now()->subHours(3))
                ->latest('decided_at')->limit(30)->get()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'table' => $o->table->label(),
                    'status' => $o->status,
                    'decided_by' => $o->decidedBy?->name,
                    'time' => $o->decided_at->timezone($tz)->format('H.i'),
                    'reason' => $o->decision_note,
                    'total' => Money::clean($o->total),
                    'summary' => $o->lines->filter(fn (GuestOrderLine $l) => $l->qty > 0 || $o->status !== GuestOrder::CONFIRMED)
                        ->map(fn (GuestOrderLine $l) => ($o->status === GuestOrder::CONFIRMED ? $l->qty : $l->ordered_qty ?? $l->qty)."× {$l->name}")->implode(', '),
                    // Dishes the kitchen or bar cancelled, for the waiter to tell the guest.
                    // Dishes on the table's bill, which a manager's PIN can cancel.
                    'billed' => $o->status === GuestOrder::CONFIRMED ? $o->lines->filter(fn (GuestOrderLine $l) => $l->billed_at && $l->qty > 0)
                        ->map(fn (GuestOrderLine $l) => ['id' => $l->id, 'name' => $l->name, 'qty' => $l->qty])->values() : [],
                    'kitchen_cancelled' => $o->cancellations->where('stage', 'dapur')->map(fn ($c) => "{$c->qty}× {$c->name}: {$c->reason}")->values(),
                    // How many dishes the kitchen and bar marked out, for the waiter taking them to the table.
                    'out' => $o->lines->whereNotNull('prepared_at')->count(),
                    'dishes' => $o->lines->whereNull('cancelled_at')->count(),
                ]),
            'menu' => MenuCategory::whereIn('id', $menu->keys())->orderBy('sequence')->orderBy('name')->get()
                ->map(fn (MenuCategory $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'items' => $menu[$c->id]->map(fn (MenuItem $i) => ['id' => $i->id, 'name' => $i->name, 'sold_out' => $i->isSoldOut(), 'unavailable' => $i->isUnavailable()])->values(),
                ]),
        ]);
    }

    public function confirm(Request $request, int $order, DecideGuestOrder $decide): RedirectResponse
    {
        $data = $request->validate([
            'lines' => ['nullable', 'array', 'max:30'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'integer', 'min:0', 'max:20'],
        ]);
        $guestOrder = $this->find($request, $order);

        $already = $decide->confirm($guestOrder, $request->attributes->get('staff'), $data['lines'] ?? []);

        return redirect()->route('staf.orders.index')->with('notice', $already ?? "Pesanan {$guestOrder->table->label()} dikonfirmasi.");
    }

    public function reject(Request $request, int $order, DecideGuestOrder $decide): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], [
            'reason.required' => 'Pilih atau tulis alasan menolak.',
            'reason.max' => 'Alasan paling banyak 200 huruf.',
        ]);
        $guestOrder = $this->find($request, $order);

        $already = $decide->reject($guestOrder, $request->attributes->get('staff'), $data['reason']);

        return redirect()->route('staf.orders.index')->with('notice', $already ?? "Pesanan {$guestOrder->table->label()} ditolak.");
    }

    /**
     * Portions already on the table's bill, cancelled with the PIN of the outlet's manager (staff role lead). The
     * bill in the Odoo cashier follows through a queued void that also leaves a note there.
     */
    public function voidLine(Request $request, int $line, CancelGuestOrder $cancel): RedirectResponse
    {
        $data = $request->validate([
            'qty' => ['required', 'integer', 'min:1', 'max:20'],
            'reason' => ['required', 'string', 'max:200'],
            'manager_id' => ['required', 'integer'],
            'pin' => ['required', 'string', 'max:12'],
        ], [
            'reason.required' => 'Pilih atau tulis alasan membatalkan.',
            'manager_id.required' => 'Pilih manager yang menyetujui.',
            'pin.required' => 'Masukkan PIN manager.',
        ]);
        $device = $request->attributes->get('device');
        $guestLine = GuestOrderLine::with('order.table')->whereKey($line)
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $device->outlet_id))->firstOrFail();

        $manager = StaffMember::where('outlet_id', $device->outlet_id)->where('role', CancelGuestOrder::MANAGER_ROLE)
            ->where('active', true)->find($data['manager_id']);
        if (! $manager) {
            throw ValidationException::withMessages(['manager_id' => 'Pilih manager outlet ini.']);
        }
        $key = "void-pin:{$device->id}:{$manager->id}";
        if (RateLimiter::tooManyAttempts($key, config('staff.pin_attempts'))) {
            throw ValidationException::withMessages(['pin' => 'Terlalu banyak PIN salah. Coba lagi dalam '.RateLimiter::availableIn($key).' detik.']);
        }
        if (! $manager->pin_hash || ! Hash::check($data['pin'], $manager->pin_hash)) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['pin' => 'PIN manager salah.']);
        }
        RateLimiter::clear($key);

        $why = $cancel->atCashier($guestLine, $request->attributes->get('staff'), $manager, (int) $data['qty'], $data['reason']);

        return back()->with('notice', $why
            ?? "{$guestLine->order->table->label()}: {$data['qty']}× {$guestLine->name} dibatalkan dari tagihan, disetujui {$manager->name}.");
    }

    /** Sold out until the outlet closes today (local time); the next day the dish is back by itself. */
    public function soldOut(Request $request, int $item): RedirectResponse
    {
        $soldOut = $request->validate(['sold_out' => ['required', 'boolean']])['sold_out'];
        $device = $request->attributes->get('device');
        $menuItem = MenuItem::where('outlet_id', $device->outlet_id)->findOrFail($item);
        // Made unavailable by the outlet's manager: only they reopen it (Kelola menu).
        if ($menuItem->isUnavailable()) {
            return back()->with('notice', "{$menuItem->name} dikosongkan kepala outlet. Buka lagi dari Kelola menu.");
        }

        $menuItem->update(['sold_out_until' => $soldOut ? now(config('app.display_timezone'))->endOfDay()->utc() : null]);

        return back()->with('notice', $soldOut ? "{$menuItem->name} ditandai habis sampai tutup hari ini." : "{$menuItem->name} tersedia lagi.");
    }

    private function find(Request $request, int $order): GuestOrder
    {
        return GuestOrder::where('outlet_id', $request->attributes->get('device')->outlet_id)->findOrFail($order);
    }
}
