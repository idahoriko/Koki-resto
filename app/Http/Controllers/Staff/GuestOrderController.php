<?php

namespace App\Http\Controllers\Staff;

use App\Customers\UpdateCustomerProfile;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\ChecksManagerPin;
use App\Models\Customer;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\StaffMember;
use App\Ordering\CancelGuestOrder;
use App\Ordering\DecideGuestOrder;
use App\Ordering\KitchenTickets;
use App\Ordering\ServeDishes;
use App\Ordering\TableOccupancy;
use App\Shifts\OutletShifts;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The service station (POS phase P3): guest orders from the QR of the device's outlet wait here until staff check
 * them with the guest at the table and confirm or refuse them; only confirmed orders go on to the kitchen. Staff also
 * mark dishes sold out for the rest of the day. Outlet and staff always come from the device and its PIN session.
 */
class GuestOrderController extends Controller
{
    use ChecksManagerPin;

    public const REJECT_REASONS = ['Tamu tidak ada di meja', 'Salah meja', 'Pesanan dobel', 'Menu habis', 'Dibatalkan tamu'];

    public function index(Request $request): Response
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');
        $tz = config('app.display_timezone');

        $occupancy = app(TableOccupancy::class);
        $occupied = function () use ($occupancy, $device) {
            static $tables;

            return $tables ??= $occupancy->tables($device->outlet);
        };

        $menu = MenuItem::where('outlet_id', $device->outlet_id)->where('active', true)->orderBy('sequence')->orderBy('id')->get()->groupBy('menu_category_id');

        return Inertia::render('staf/Pesanan', [
            'outlet' => $device->outlet->name,
            'staff' => $staff->name,
            'ordering' => (bool) $device->outlet->qr_ordering,
            'reasons' => self::REJECT_REASONS,
            'profileChoices' => [
                'age_groups' => self::choices(Customer::AGE_GROUPS),
                'genders' => self::choices(Customer::GENDERS),
                'types' => self::choices(Customer::TYPES),
            ],
            'voidReasons' => CancelGuestOrder::CASHIER_REASONS,
            'kitchenReasons' => CancelGuestOrder::KITCHEN_REASONS,
            // Whose PIN approves cancelling a dish already on the bill.
            'managers' => StaffMember::where('outlet_id', $device->outlet_id)->where('role', CancelGuestOrder::MANAGER_ROLE)
                ->where('active', true)->orderBy('name')->get(['id', 'name']),
            // Portions out of the kitchen and bar not served yet, for the link to Siap saji.
            'readyCount' => fn () => (int) ServeDishes::waiting($device->outlet)->sum('qty'),
            // Kitchen and bar tickets not printing (printer off, page closed, tickets waiting).
            'printerProblems' => fn () => app(KitchenTickets::class)->problems($device->outlet),
            // The outlet's shift: open since when and by whom (null: not open).
            'shift' => fn () => app(OutletShifts::class)->status($device->outlet),
            // Tables in use: their bills, which the waiter can move, and the cashier marks paid.
            'occupied' => fn () => $occupied(),
            'freeTables' => fn () => $occupancy->freeTables($device->outlet)->map(fn ($t) => ['id' => $t->id, 'label' => $t->label()])->values(),
            'waiting' => fn () => GuestOrder::with(['lines', 'table', 'customer' => fn ($q) => $q->withCount(['orders' => fn ($o) => $o->where('status', GuestOrder::CONFIRMED)])])
                ->where('outlet_id', $device->outlet_id)->where('status', GuestOrder::WAITING)
                ->orderBy('created_at')->orderBy('id')->limit(50)->get()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'revision' => $o->revision,
                    // The guest changed the order from their phone since sending it.
                    'revised' => $o->revised_at !== null,
                    'table' => $o->place(),
                    'placed_at' => $o->created_at->toIso8601String(),
                    'time' => $o->created_at->timezone($tz)->format('H.i'),
                    'total' => Money::clean($o->total),
                    'customer' => self::customer($o),
                    // The table is in use: the order joins one of its unpaid bills, or the waiter splits it off.
                    'bills' => $o->table->takeaway ? [] : collect(collect($occupied())->firstWhere('table_id', $o->dining_table_id)['bills'] ?? [])->where('paid', false)->values(),
                    'lines' => $o->lines->map(fn (GuestOrderLine $l) => [
                        'id' => $l->id,
                        'name' => $l->name,
                        'qty' => $l->qty,
                        'options' => array_map(fn ($opt) => $opt['value'], $l->options),
                        'note' => $l->note,
                        'unit' => Money::clean($l->display_price),
                    ]),
                ]),
            'recent' => fn () => GuestOrder::with(['lines', 'table', 'decidedBy', 'cancellations', 'customer' => fn ($q) => $q->withCount(['orders' => fn ($o) => $o->where('status', GuestOrder::CONFIRMED)])])
                ->where('outlet_id', $device->outlet_id)->whereIn('status', [GuestOrder::CONFIRMED, GuestOrder::REJECTED, GuestOrder::CANCELLED])
                ->where('decided_at', '>=', now()->subHours(3))
                ->latest('decided_at')->limit(30)->get()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'table' => $o->place(),
                    'status' => $o->status,
                    'decided_by' => $o->decidedBy?->name,
                    'time' => $o->decided_at->timezone($tz)->format('H.i'),
                    'reason' => $o->decision_note,
                    'total' => Money::clean($o->total),
                    'customer' => self::customer($o),
                    'summary' => $o->lines->filter(fn (GuestOrderLine $l) => $l->qty > 0 || $o->status !== GuestOrder::CONFIRMED)
                        ->map(fn (GuestOrderLine $l) => ($o->status === GuestOrder::CONFIRMED ? $l->qty : $l->ordered_qty ?? $l->qty)."× {$l->name}")->implode(', '),
                    // Dishes the kitchen or bar cancelled, for the waiter to tell the guest.
                    // Dishes on the table's bill, which a manager's PIN can cancel; with printed tickets also dishes
                    // still being made (kitchen: true), since there is no kitchen screen to cancel them from.
                    'billed' => $o->status === GuestOrder::CONFIRMED ? $o->lines->each->setRelation('order', $o)
                        ->filter(fn (GuestOrderLine $l) => $l->onBill() || CancelGuestOrder::ticketUnserved($l))
                        ->map(fn (GuestOrderLine $l) => ['id' => $l->id, 'name' => $l->name, 'qty' => $l->qty, 'kitchen' => CancelGuestOrder::ticketUnserved($l)])->values() : [],
                    // Printed tickets: whether they all came out of the printers (null: no tickets).
                    'tickets' => $o->status === GuestOrder::CONFIRMED ? KitchenTickets::printedAll($o) : null,
                    'kitchen_cancelled' => $o->cancellations->where('stage', 'dapur')->map(fn ($c) => "{$c->qty}× {$c->name}: {$c->reason}")->values(),
                    // How many dishes the kitchen and bar marked out, and waiters took to the table.
                    'out' => $o->lines->whereNotNull('prepared_at')->count(),
                    'served' => $o->lines->whereNotNull('served_at')->count(),
                    'dishes' => $o->lines->whereNull('cancelled_at')->count(),
                ]),
            // Dishes the waiter can add when confirming, priced as on the guest's menu.
            'dishes' => $menu->flatten()->filter(fn (MenuItem $i) => ! $i->isSoldOut())->map(fn (MenuItem $i) => [
                'id' => $i->id,
                'name' => $i->name,
                'description' => null,
                'price' => Money::clean($i->display_price),
                'options' => array_map(fn ($o) => [
                    'name' => $o['name'],
                    'multiple' => ($o['display_type'] ?? 'radio') === 'multi',
                    'values' => array_map(fn ($v) => ['id' => $v['id'], 'name' => $v['name'], 'extra' => $v['display_extra']], $o['values']),
                ], $i->options ?? []),
            ])->values(),
            'menu' => MenuCategory::whereIn('id', $menu->keys())->orderBy('sequence')->orderBy('name')->get()
                ->map(fn (MenuCategory $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'items' => $menu[$c->id]->map(fn (MenuItem $i) => ['id' => $i->id, 'name' => $i->name, 'sold_out' => $i->isSoldOut(), 'unavailable' => $i->isUnavailable()])->values(),
                ]),
        ]);
    }

    public function confirm(Request $request, int $order, DecideGuestOrder $decide, UpdateCustomerProfile $profile): RedirectResponse
    {
        $data = $request->validate([
            'lines' => ['nullable', 'array', 'max:30'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'integer', 'min:0', 'max:20'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
            'bill' => ['nullable', 'regex:/^(gabung|pisah|\d{1,10})$/'],
            'added' => ['nullable', 'array', 'max:20'],
            'added.*.item_id' => ['required', 'integer'],
            'added.*.qty' => ['required', 'integer', 'min:1', 'max:20'],
            'added.*.option_ids' => ['present', 'array', 'max:20'],
            'added.*.option_ids.*' => ['integer'],
            'added.*.note' => ['nullable', 'string', 'max:200'],
            'revision' => ['nullable', 'integer', 'min:0'],
            ...self::profileRules(),
        ], [
            'lines.*.qty.max' => 'Paling banyak 20 porsi per menu.',
            'added.*.qty.max' => 'Paling banyak 20 porsi per menu.',
        ]);
        $guestOrder = $this->find($request, $order);

        $already = $decide->confirm($guestOrder, $request->attributes->get('staff'), $data['lines'] ?? [], $data['added'] ?? [],
            isset($data['revision']) ? (int) $data['revision'] : null, isset($data['bill']) ? (string) $data['bill'] : null);
        if (! $already && $guestOrder->customer && isset($data['customer'])) {
            $profile->handle($guestOrder->customer, $request->attributes->get('staff'), $data['customer']);
        }

        return redirect()->route('staf.orders.index')->with('notice', $already ?? "Pesanan {$guestOrder->place()} dikonfirmasi.");
    }

    public function reject(Request $request, int $order, DecideGuestOrder $decide): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], [
            'reason.required' => 'Pilih atau tulis alasan menolak.',
            'reason.max' => 'Alasan paling banyak 200 huruf.',
        ]);
        $guestOrder = $this->find($request, $order);

        $already = $decide->reject($guestOrder, $request->attributes->get('staff'), $data['reason']);

        return redirect()->route('staf.orders.index')->with('notice', $already ?? "Pesanan {$guestOrder->place()} ditolak.");
    }

    /** Staff complete or correct the guest's details later, from the list of decided orders. */
    public function customerProfile(Request $request, int $order, UpdateCustomerProfile $profile): RedirectResponse
    {
        $data = $request->validate(['customer' => ['required', 'array'], ...self::profileRules()]);
        $guestOrder = $this->find($request, $order);
        if (! $guestOrder->customer) {
            return back()->with('notice', 'Pesanan ini tidak punya data tamu.');
        }

        $profile->handle($guestOrder->customer, $request->attributes->get('staff'), $data['customer']);

        return back()->with('notice', "Data tamu {$guestOrder->customer->name} disimpan.");
    }

    /** @return array<string, array<int, mixed>> */
    private static function profileRules(): array
    {
        return [
            'customer' => ['nullable', 'array'],
            'customer.age_group' => ['nullable', Rule::in(array_keys(Customer::AGE_GROUPS))],
            'customer.gender' => ['nullable', Rule::in(array_keys(Customer::GENDERS))],
            'customer.customer_type' => ['nullable', Rule::in(array_keys(Customer::TYPES))],
            'customer.notes' => ['nullable', 'string', 'max:300'],
        ];
    }

    /** @param  array<string, string>  $labels */
    private static function choices(array $labels): array
    {
        return collect($labels)->map(fn ($label, $value) => ['value' => (string) $value, 'label' => $label])->values()->all();
    }

    /** The guest who ordered, as the waiter needs them at the table. */
    private static function customer(GuestOrder $o): ?array
    {
        // An ojol order's name (the platform's order number) is already in its place: "GoFood · F-123".
        if (! $o->customer_name || $o->channel) {
            return null;
        }
        $c = $o->customer;

        return [
            'name' => $o->customer_name,
            'phone' => Customer::readablePhone($o->customer_phone),
            // Earlier confirmed orders, so staff can greet a regular.
            'visits' => $c ? max(0, $c->orders_count - ($o->status === GuestOrder::CONFIRMED ? 1 : 0)) : 0,
            'age_group' => $c?->age_group,
            'gender' => $c?->gender,
            'customer_type' => $c?->customer_type,
            'notes' => $c?->notes,
        ];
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

        $manager = $this->managerByPin($device, (int) $data['manager_id'], $data['pin']);

        // A dish of a printed ticket still being made: cancelled before it reaches the table, with a cancel ticket.
        if (CancelGuestOrder::ticketUnserved($guestLine)) {
            $why = $cancel->beforeServed($guestLine, $request->attributes->get('staff'), $manager, (int) $data['qty'], $data['reason']);

            return back()->with('notice', $why
                ?? "{$guestLine->order->place()}: {$data['qty']}× {$guestLine->name} dibatalkan, disetujui {$manager->name}. Tiket BATAL dicetak ke ".(MenuCategory::STATION_LABELS[$guestLine->station] ?? 'dapur').'.');
        }

        $why = $cancel->atCashier($guestLine, $request->attributes->get('staff'), $manager, (int) $data['qty'], $data['reason']);

        return back()->with('notice', $why
            ?? "{$guestLine->order->place()}: {$data['qty']}× {$guestLine->name} dibatalkan dari tagihan, disetujui {$manager->name}.");
    }

    /** The order's tickets again, for dishes not served yet (a ticket lost, a printer jammed). */
    public function reprint(Request $request, int $order, KitchenTickets $tickets): RedirectResponse
    {
        $data = $request->validate(['manager_id' => ['required', 'integer'], 'pin' => ['required', 'string', 'max:12']]);
        $guestOrder = $this->find($request, $order);
        if ($guestOrder->status !== GuestOrder::CONFIRMED || ! $guestOrder->kitchen_tickets) {
            return back()->with('notice', "Pesanan {$guestOrder->place()} tidak memakai tiket printer.");
        }
        $manager = $this->managerByPin($request->attributes->get('device'), (int) $data['manager_id'], $data['pin']);
        $made = $tickets->reprint($guestOrder, $manager);

        return back()->with('notice', $made
            ? "Tiket {$guestOrder->place()} dicetak ulang untuk menu yang belum diantar, disetujui {$manager->name}."
            : "Semua menu {$guestOrder->place()} sudah diantar atau dibatalkan, tidak ada yang dicetak ulang.");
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
