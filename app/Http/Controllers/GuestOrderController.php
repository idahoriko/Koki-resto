<?php

namespace App\Http\Controllers;

use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Ordering\CancelGuestOrder;
use App\Ordering\PlaceGuestOrder;
use App\Support\Money;
use App\Support\Phone;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guests ordering from the QR on their table (POS phase P2): send the cart, then follow the order while the
 * service station confirms it. The table, and with it the tenant and outlet, always come from the QR code.
 */
class GuestOrderController extends Controller
{
    public function store(Request $request, string $code, CurrentTenant $tenant, PlaceGuestOrder $place): Response
    {
        $table = DiningTable::fromQrCode($code);
        if (! $table) {
            return CustomerMenuController::notFound($request);
        }
        $tenant->set($table->tenant_id);

        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'guest' => ['required', 'array'],
            'guest.name' => ['required', 'string', 'min:2', 'max:60'],
            // An ojol order carries the platform's order number or the driver's name, without a phone.
            'guest.phone' => [$table->channel ? 'nullable' : 'required', 'string', 'max:20'],
            'guest.consent' => ['boolean'],
            ...self::lineRules(),
            'location' => ['nullable', 'array'],
            'location.lat' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.lng' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.accuracy' => ['required_with:location', 'numeric', 'min:0'],
        ], [
            'guest.required' => 'Isi nama dan nomor HP Anda.',
            'guest.name.required' => 'Isi nama Anda.',
            'guest.name.min' => 'Isi nama Anda.',
            'guest.name.max' => 'Nama paling banyak 60 huruf.',
            'guest.phone.required' => 'Isi nomor HP Anda.',
            'guest.phone.max' => 'Nomor HP tidak dikenali. Contoh: 0812 3456 7890.',
            ...self::lineMessages(),
            'location.*' => 'Lokasi HP tidak terbaca. Coba kirim lagi.',
        ]);

        $phone = $table->channel ? null : Phone::normalize($data['guest']['phone']);
        if (! $phone && ! $table->channel) {
            throw ValidationException::withMessages(['guest.phone' => 'Nomor HP tidak dikenali. Contoh: 0812 3456 7890.']);
        }
        $guest = ['name' => preg_replace('/\s+/', ' ', trim($data['guest']['name'])), 'phone' => $phone];
        if (array_key_exists('consent', $data['guest'])) {
            $guest['consent'] = (bool) $data['guest']['consent'];
        }

        $order = $place->handle($table, strtolower($data['client_ref']), $data['lines'], $guest, $data['location'] ?? null);

        return redirect()->route('guest.order', [$table->qr_code, $order->client_ref]);
    }

    /**
     * The guest changes their order while it waits for the service station: the whole list of dishes is sent again
     * from the cart, with the version the order page showed.
     */
    public function update(Request $request, string $code, string $ref, CurrentTenant $tenant, PlaceGuestOrder $place): Response
    {
        $table = DiningTable::fromQrCode($code);
        if (! $table) {
            return CustomerMenuController::notFound($request);
        }
        $tenant->set($table->tenant_id);
        $order = GuestOrder::atTable($table)->where('client_ref', strtolower($ref))->first();
        if (! $order) {
            return CustomerMenuController::notFound($request, 'Pesanan ini tidak ditemukan untuk meja ini.');
        }

        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            ...self::lineRules(),
        ], self::lineMessages());

        $why = $place->revise($order, $data['lines'], (int) $data['revision']);
        if ($why) {
            throw ValidationException::withMessages(['order' => $why]);
        }

        return redirect()->route('guest.order', [$table->qr_code, $order->client_ref]);
    }

    /** @return array<string, array<int, string>> */
    private static function lineRules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1', 'max:'.PlaceGuestOrder::MAX_LINES],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:'.PlaceGuestOrder::MAX_QTY],
            'lines.*.option_ids' => ['present', 'array', 'max:20'],
            'lines.*.option_ids.*' => ['integer'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array<string, string> */
    private static function lineMessages(): array
    {
        return [
            'lines.required' => 'Pesanan masih kosong.',
            'lines.max' => 'Pesanan terlalu banyak untuk sekali kirim. Kirim sebagian dulu.',
            'lines.*.qty.max' => 'Paling banyak '.PlaceGuestOrder::MAX_QTY.' porsi per menu. Untuk lebih, panggil pelayan.',
            'lines.*.note.max' => 'Catatan paling banyak 200 huruf.',
        ];
    }

    /** The guest cancels the whole order while it waits for the service station; after that, a waiter is needed. */
    public function cancel(Request $request, string $code, string $ref, CurrentTenant $tenant, CancelGuestOrder $cancel): Response
    {
        $table = DiningTable::fromQrCode($code);
        if (! $table) {
            return CustomerMenuController::notFound($request);
        }
        $tenant->set($table->tenant_id);
        $order = GuestOrder::atTable($table)->where('client_ref', strtolower($ref))->first();
        if (! $order) {
            return CustomerMenuController::notFound($request, 'Pesanan ini tidak ditemukan untuk meja ini.');
        }

        $why = $cancel->byGuest($order);
        $back = redirect()->route('guest.order', [$table->qr_code, $order->client_ref]);

        return $why ? $back->withErrors(['order' => $why]) : $back;
    }

    public function show(Request $request, string $code, string $ref, CurrentTenant $tenant): Response
    {
        $table = DiningTable::fromQrCode($code);
        if (! $table) {
            return CustomerMenuController::notFound($request);
        }
        $tenant->set($table->tenant_id);

        $order = GuestOrder::atTable($table)->where('client_ref', strtolower($ref))->with(['lines', 'cancellations'])->first();
        if (! $order) {
            return CustomerMenuController::notFound($request, 'Pesanan ini tidak ditemukan untuk meja ini.');
        }

        return Inertia::render('pesan/Pesanan', [
            'outlet' => CustomerMenuController::outlet($table->outlet),
            'table' => $table->label(),
            'code' => $table->qr_code,
            'order' => [
                'client_ref' => $order->client_ref,
                'status' => $order->status,
                'reason' => $order->status === GuestOrder::REJECTED ? $order->decision_note : null,
                'can_cancel' => $order->status === GuestOrder::WAITING,
                'can_edit' => $order->status === GuestOrder::WAITING,
                'revision' => $order->revision,
                'placed_at' => $order->created_at->timezone(config('app.display_timezone'))->format('H.i'),
                'item_count' => $order->item_count,
                'total' => Money::clean($order->total),
                'lines' => $order->lines->map(fn (GuestOrderLine $l) => [
                    // For putting the order back in the cart to change it.
                    'item_id' => $l->menu_item_id,
                    'option_ids' => array_map(fn ($o) => (int) $o['value_id'], $l->options),
                    'name' => $l->name,
                    'qty' => $l->qty,
                    'ordered_qty' => $l->ordered_qty,
                    'ready' => $l->prepared_at !== null,
                    'served' => $l->served_at !== null,
                    // Portions cancelled once the order was in the kitchen, with why, for the guest to see.
                    'cancelled' => $order->cancellations->where('guest_order_line_id', $l->id)->whereIn('stage', ['dapur', 'kasir'])
                        ->map(fn ($c) => ['qty' => $c->qty, 'by' => $c->stage === 'dapur' ? 'dapur' : 'kasir', 'reason' => $c->reason])->values(),
                    'options' => array_map(fn ($o) => $o['value'], $l->options),
                    'note' => $l->note,
                    'subtotal' => Money::clean($l->display_price * $l->qty),
                ]),
            ],
        ])->toResponse($request);
    }
}
