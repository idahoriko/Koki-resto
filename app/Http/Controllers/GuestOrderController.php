<?php

namespace App\Http\Controllers;

use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Ordering\PlaceGuestOrder;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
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
            'lines' => ['required', 'array', 'min:1', 'max:'.PlaceGuestOrder::MAX_LINES],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:'.PlaceGuestOrder::MAX_QTY],
            'lines.*.option_ids' => ['present', 'array', 'max:20'],
            'lines.*.option_ids.*' => ['integer'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
            'location' => ['nullable', 'array'],
            'location.lat' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.lng' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.accuracy' => ['required_with:location', 'numeric', 'min:0'],
        ], [
            'lines.required' => 'Pesanan masih kosong.',
            'lines.max' => 'Pesanan terlalu banyak untuk sekali kirim. Kirim sebagian dulu.',
            'lines.*.qty.max' => 'Paling banyak '.PlaceGuestOrder::MAX_QTY.' porsi per menu. Untuk lebih, panggil pelayan.',
            'lines.*.note.max' => 'Catatan paling banyak 200 huruf.',
            'location.*' => 'Lokasi HP tidak terbaca. Coba kirim lagi.',
        ]);

        $order = $place->handle($table, strtolower($data['client_ref']), $data['lines'], $data['location'] ?? null);

        return redirect()->route('guest.order', [$table->qr_code, $order->client_ref]);
    }

    public function show(Request $request, string $code, string $ref, CurrentTenant $tenant): Response
    {
        $table = DiningTable::fromQrCode($code);
        if (! $table) {
            return CustomerMenuController::notFound($request);
        }
        $tenant->set($table->tenant_id);

        $order = GuestOrder::where('dining_table_id', $table->id)->where('client_ref', strtolower($ref))->with('lines')->first();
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
                'placed_at' => $order->created_at->timezone(config('app.display_timezone'))->format('H.i'),
                'item_count' => $order->item_count,
                'total' => Money::clean($order->total),
                'lines' => $order->lines->map(fn (GuestOrderLine $l) => [
                    'name' => $l->name,
                    'qty' => $l->qty,
                    'ordered_qty' => $l->ordered_qty,
                    'ready' => $l->prepared_at !== null,
                    'options' => array_map(fn ($o) => $o['value'], $l->options),
                    'note' => $l->note,
                    'subtotal' => Money::clean($l->display_price * $l->qty),
                ]),
            ],
        ])->toResponse($request);
    }
}
