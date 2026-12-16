<?php

namespace App\Http\Controllers;

use App\Models\ChannelPrice;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Ordering\ChangedBy;
use App\Ordering\ChannelPrices;
use App\Ordering\TableEditor;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Back office: each outlet's tables (copied from Odoo by SyncMenu) with the QR sticker guests scan. Back office prints
 * stickers, replaces a code when a sticker must stop working, and (gate manage-menu) adds tables, changes their number
 * or seats, or takes them out of the floor plan with the rules of TableEditor, sent to the Odoo cashier at once.
 */
class DiningTableController extends Controller
{
    public function __construct(private TableEditor $editor) {}

    public function index(Request $request, CurrentTenant $tenant): Response
    {
        $outlets = Outlet::orderBy('name')->get(['id', 'name', 'odoo_pos_config_id', 'qr_ordering', 'bills_to_odoo', 'kitchen_tickets', 'latitude', 'longitude', 'order_radius_m']);
        $outlet = MenuController::pick($outlets, $request);
        $inUse = $outlet ? $this->editor->tables($outlet) : collect();

        return Inertia::render('meja/Index', [
            'outlets' => $outlets->map->only('id', 'name')->values(),
            'outlet' => $outlet ? [
                ...$outlet->only('id', 'name', 'qr_ordering', 'bills_to_odoo', 'kitchen_tickets', 'order_radius_m'),
                'has_cashier' => (bool) $outlet->odoo_pos_config_id,
                'coordinates' => $outlet->checksOrderLocation() ? self::coordinates($outlet->latitude, $outlet->longitude) : null,
            ] : null,
            'defaultRadius' => (int) config('ordering.radius_m'),
            'tables' => $outlet ? DiningTable::where('outlet_id', $outlet->id)->orderBy('floor_name')->orderBy('number')->get()
                ->map(fn (DiningTable $t) => [
                    'id' => $t->id,
                    'label' => $t->label(),
                    'number' => $t->number,
                    'floor_name' => $t->floor_name,
                    'seats' => $t->seats,
                    'active' => $t->active,
                    'takeaway' => $t->takeaway,
                    'channel' => $t->channel,
                    'qr_url' => $t->qrUrl(),
                ]) : [],
            'lastSync' => MenuController::lastSync($tenant),
            // Ojol platforms and how many dishes each sells here (prices from koki:harga-ojol).
            'channels' => $outlet ? collect(ChannelPrices::CHANNELS)->map(fn ($label, $key) => [
                'key' => $key, 'label' => $label,
                'dishes' => ChannelPrice::where('outlet_id', $outlet->id)->where('channel', $key)->count(),
            ])->values() : [],
            'canManage' => Gate::allows('manage-menu'),
            'ready' => $outlet && $this->editor->floor($outlet) !== null,
            'totals' => TableEditor::totals($inUse),
            'nextNumber' => ((int) $inUse->max('number')) + 1,
            'maxSeats' => TableEditor::MAX_SEATS,
            'changes' => $outlet ? $this->editor->recentChanges($outlet) : [],
        ]);
    }

    public function store(Request $request, Outlet $outlet): RedirectResponse
    {
        $by = $this->changedBy($request);

        return back()->with('notice', $this->editor->add($outlet, $this->editor->validated($request), $by));
    }

    public function update(Request $request, DiningTable $diningTable): RedirectResponse
    {
        $by = $this->changedBy($request);

        return back()->with('notice', $this->editor->update($this->inUse($diningTable), $this->editor->validated($request), $by));
    }

    public function deactivate(Request $request, DiningTable $diningTable): RedirectResponse
    {
        $by = $this->changedBy($request);
        $ref = $request->validate(['client_ref' => ['required', 'uuid']])['client_ref'];

        return back()->with('notice', $this->editor->deactivate($this->inUse($diningTable), $ref, $by));
    }

    /** A sheet of QR cards, one per table in use, to print and stick on the tables. */
    public function print(Request $request): Response
    {
        Gate::authorize('manage-menu');
        $outlets = Outlet::orderBy('name')->get(['id', 'name', 'brand', 'odoo_pos_config_id']);
        $outlet = MenuController::pick($outlets, $request);

        return Inertia::render('meja/Cetak', [
            'outlet' => $outlet?->only('id', 'name', 'brand'),
            'back' => ['href' => route('tables.index', ['outlet' => $outlet?->id]), 'label' => 'Meja & QR'],
            'tables' => $outlet ? DiningTable::where('outlet_id', $outlet->id)->where('active', true)->orderBy('floor_name')->orderBy('number')->get()
                ->map(fn (DiningTable $t) => ['id' => $t->id, 'label' => $t->label(), 'floor_name' => $t->floor_name, 'qr_url' => $t->qrUrl()]) : [],
        ]);
    }

    /**
     * Whether guests may order from the QR at this outlet. Off by default: an order waits for staff to confirm it
     * with the guest, so the outlet opens it once someone watches incoming orders. When off, the QR shows the menu.
     */
    /**
     * The outlet's take away QR, put at the cashier: guests (or the cashier) order from it like from a table, each
     * order its own bill. Made once; asking again keeps the same code.
     */
    public function takeaway(Request $request, Outlet $outlet): RedirectResponse
    {
        Gate::authorize('manage-menu');
        $channel = $request->validate(['channel' => ['nullable', Rule::in(array_keys(ChannelPrices::CHANNELS))]])['channel'] ?? null;
        $table = DiningTable::takeawayFor($outlet, $channel);
        if (! $table->active) {
            $table->forceFill(['active' => true])->save();
        }

        return back()->with('notice', $channel
            ? "QR {$table->label()} {$outlet->name} siap. Staf memindainya untuk memasukkan pesanan {$table->label()} dengan harga {$table->label()}."
            : "QR Take Away {$outlet->name} siap. Cetak lalu taruh di kasir.");
    }

    public function ordering(Request $request, Outlet $outlet): RedirectResponse
    {
        Gate::authorize('manage-menu');
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];

        $outlet->forceFill(['qr_ordering' => (bool) $on])->save();

        return back()->with('notice', $on
            ? "Pelanggan di {$outlet->name} sekarang bisa memesan dari QR meja."
            : "Pesanan dari QR di {$outlet->name} ditutup. QR meja hanya menampilkan menu.");
    }

    /**
     * Whether dishes out of the kitchen and bar go on the table's bill in the outlet's Odoo cashier. Off while the
     * outlet's cashier still works elsewhere (Obonk Solo on Odoo 12 until 1 Jan 2027): orders confirmed meanwhile
     * wait on the cashier's recap (Rekap kasir) for the cashier to copy by hand.
     */
    public function billing(Request $request, Outlet $outlet): RedirectResponse
    {
        Gate::authorize('manage-menu');
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];

        $outlet->forceFill(['bills_to_odoo' => (bool) $on])->save();

        return back()->with('notice', $on
            ? "Menu yang diantar ke meja di {$outlet->name} sekarang masuk tagihan kasir Odoo."
            : "Tagihan meja {$outlet->name} tidak dikirim ke kasir Odoo. Kasir menyalin pesanan dari Rekap kasir.");
    }

    /**
     * Whether the kitchen and bar get printed tickets (Bluetooth receipt printers, page Printer dapur/bar) instead of
     * the kitchen and bar screens. Orders confirmed from now on print; earlier ones stay on the screens.
     */
    public function tickets(Request $request, Outlet $outlet): RedirectResponse
    {
        Gate::authorize('manage-menu');
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];

        $outlet->forceFill(['kitchen_tickets' => (bool) $on])->save();

        return back()->with('notice', $on
            ? "Dapur dan bar {$outlet->name} memakai printer: pesanan yang dikonfirmasi setelah ini dicetak sebagai tiket."
            : "Dapur dan bar {$outlet->name} kembali memakai layar.");
    }

    /**
     * Where the outlet is, as Google Maps shows it ("-7.56772, 110.81153"), and how close a phone must be to order.
     * Empty coordinates switch the check off.
     */
    public function location(Request $request, Outlet $outlet): RedirectResponse
    {
        Gate::authorize('manage-menu');
        $data = $request->validate([
            'coordinates' => ['nullable', 'string', 'max:60', 'regex:/^\s*-?\d{1,3}(\.\d+)?\s*,\s*-?\d{1,3}(\.\d+)?\s*$/'],
            'radius' => ['nullable', 'integer', 'between:30,2000'],
        ], [
            'coordinates.regex' => 'Tulis koordinat seperti di Google Maps, mis. -7.56772, 110.81153.',
            'radius.between' => 'Radius antara 30 dan 2.000 meter.',
        ]);

        if (blank($data['coordinates'] ?? null)) {
            $outlet->forceFill(['latitude' => null, 'longitude' => null, 'order_radius_m' => null])->save();

            return back()->with('notice', "Lokasi {$outlet->name} dihapus. Pesanan dari QR tidak dicek lokasinya.");
        }

        [$lat, $lng] = array_map('floatval', explode(',', $data['coordinates']));
        if (abs($lat) > 90 || abs($lng) > 180) {
            throw ValidationException::withMessages(['coordinates' => 'Koordinat di luar peta. Salin ulang dari Google Maps.']);
        }
        $outlet->forceFill(['latitude' => $lat, 'longitude' => $lng, 'order_radius_m' => $data['radius'] ?? null])->save();
        $radius = $outlet->order_radius_m ?: (int) config('ordering.radius_m');

        return back()->with('notice', "Lokasi {$outlet->name} disimpan. Pesanan dari QR hanya diterima dari HP dalam radius {$radius} m.");
    }

    private function changedBy(Request $request): ChangedBy
    {
        Gate::authorize('manage-menu');

        return ChangedBy::backOffice($request->user());
    }

    /** A table on the floor plan; one taken out of it (or gone from Odoo) is only listed. */
    private function inUse(DiningTable $table): DiningTable
    {
        // The take away QR is the app's own: no number, seats, or place in the Odoo floor plan.
        abort_unless($table->active && ! $table->takeaway, 404);

        return $table;
    }

    private static function coordinates(float $lat, float $lng): string
    {
        $fmt = fn (float $v) => rtrim(rtrim(number_format($v, 7, '.', ''), '0'), '.');

        return $fmt($lat).', '.$fmt($lng);
    }

    /** The old sticker stops working at once; the table keeps its Odoo link. */
    public function regenerate(DiningTable $diningTable): RedirectResponse
    {
        Gate::authorize('manage-menu');

        $diningTable->update(['qr_code' => DiningTable::newQrCode()]);

        return back()->with('notice', "Kode QR {$diningTable->label()} diganti. Cetak dan tempel stiker baru; stiker lama tidak berlaku lagi.");
    }
}
