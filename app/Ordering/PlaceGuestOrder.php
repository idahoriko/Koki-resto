<?php

namespace App\Ordering;

use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Support\Geo;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Keeps an order a guest sent from the QR on their table. Only the dishes, quantities, chosen options and notes
 * come from the phone; names and prices come from the outlet's menu (copied from Odoo) at this moment.
 *
 * The phone's client_ref makes a retry safe: the same ref from the same table returns the order already kept.
 * The order then waits for the service station; nothing reaches the kitchen or Odoo from here.
 *
 * Guests order over any internet connection. When back office set the outlet's location, the phone also sends its
 * own and the order is taken only within the outlet's radius; only the distance is kept. A phone can lie about its
 * location, so this keeps away orders from someone with a photo of the QR at home; the service station still
 * confirms every order at the table.
 */
class PlaceGuestOrder
{
    public const MAX_LINES = 30;

    public const MAX_QTY = 20;

    /**
     * @param  array<int, array{item_id: int, qty: int, option_ids?: array<int, int>, note?: ?string}>  $lines
     * @param  array{name: string, phone: string, consent?: bool}  $guest  who orders; phone already normalized (62…)
     * @param  array{lat: float, lng: float, accuracy: float}|null  $location  the phone's reading
     */
    public function handle(DiningTable $table, string $clientRef, array $lines, array $guest, ?array $location = null): GuestOrder
    {
        if ($order = $this->sent($table, $clientRef)) {
            return $order;
        }
        if (! $table->outlet->qr_ordering) {
            throw ValidationException::withMessages(['order' => 'Pemesanan dari meja belum dibuka di outlet ini. Silakan panggil pelayan untuk memesan.']);
        }
        // Ojol orders are entered by staff at the outlet: no location, and the platform's guest is not ours to keep.
        [$distance, $accuracy] = $table->channel ? [null, null] : $this->nearby($table->outlet, $location);

        $rows = $this->rows($table->outlet_id, $lines, 'lines', $table->channel);

        try {
            return DB::transaction(function () use ($table, $clientRef, $rows, $distance, $accuracy, $guest) {
                $customer = $table->channel ? null : $this->customer($table, $guest);
                $order = GuestOrder::create([
                    'outlet_id' => $table->outlet_id,
                    'dining_table_id' => $table->id,
                    'channel' => $table->channel,
                    'customer_id' => $customer?->id,
                    'customer_name' => $customer?->name ?? $guest['name'],
                    'customer_phone' => $customer?->phone,
                    'client_ref' => $clientRef,
                    'status' => GuestOrder::WAITING,
                    'item_count' => array_sum(array_column($rows, 'qty')),
                    'total' => Money::clean(array_sum(array_map(fn ($r) => $r['display_price'] * $r['qty'], $rows))),
                    'distance_m' => $distance,
                    'location_accuracy_m' => $accuracy,
                ]);
                foreach ($rows as $row) {
                    GuestOrderLine::create(['guest_order_id' => $order->id, ...$row]);
                }

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            // The same order arrived twice at once.
            return $this->sent($table, $clientRef)
                ?? throw ValidationException::withMessages(['order' => 'Pesanan belum terkirim. Coba kirim lagi.']);
        }
    }

    /**
     * The guest changes their order from the phone while it still waits for the service station: the lines are
     * replaced as a new order would be (names and prices from the menu now). $revision is the version the phone
     * showed, so an edit made from an older page (or after a waiter's look) is refused instead of overwriting.
     *
     * @param  array<int, array{item_id: int, qty: int, option_ids?: array<int, int>, note?: ?string}>  $lines
     * @return string|null why nothing changed, or null when the order now holds these lines
     */
    public function revise(GuestOrder $order, array $lines, int $revision): ?string
    {
        $rows = $this->rows($order->outlet_id, $lines, 'lines', $order->channel);

        return DB::transaction(function () use ($order, $rows, $revision) {
            $order = GuestOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== GuestOrder::WAITING) {
                return $order->status === GuestOrder::CONFIRMED
                    ? 'Pesanan sudah dikonfirmasi pelayan, jadi tidak bisa diubah lagi. Tambahan dipesan sebagai pesanan baru.'
                    : 'Pesanan ini sudah tidak diproses, jadi tidak bisa diubah.';
            }
            if ($order->revision !== $revision) {
                return 'Pesanan ini baru saja diubah. Periksa pesanan terbaru, lalu ubah lagi bila perlu.';
            }

            $order->lines()->delete();
            foreach ($rows as $row) {
                GuestOrderLine::create(['guest_order_id' => $order->id, ...$row]);
            }
            $order->forceFill([
                'revision' => $order->revision + 1,
                'revised_at' => now(),
                'item_count' => array_sum(array_column($rows, 'qty')),
                'total' => Money::clean(array_sum(array_map(fn ($r) => $r['display_price'] * $r['qty'], $rows))),
            ])->save();

            return null;
        });
    }

    /**
     * Order lines for dishes of the outlet's menu, priced and named from the menu now. Only the dish, portions,
     * chosen options and note come from the phone (or the waiter's screen).
     *
     * @param  array<int, array{item_id: int, qty: int, option_ids?: array<int, int>, note?: ?string}>  $lines
     * @return array<int, array<string, mixed>>
     */
    public function rows(int $outletId, array $lines, string $field = 'lines', ?string $channel = null): array
    {
        $items = MenuItem::with('category')->where('outlet_id', $outletId)->where('active', true)
            ->whereIn('id', array_map(fn ($l) => (int) $l['item_id'], $lines))->get()->keyBy('id');
        $items = ChannelPrices::apply($items, $channel);

        $rows = [];
        foreach (array_values($lines) as $i => $line) {
            $item = $items[(int) $line['item_id']] ?? null;
            if (! $item) {
                throw ValidationException::withMessages(["$field.$i" => 'Salah satu menu sudah tidak tersedia. Hapus dari pesanan, lalu kirim lagi.']);
            }
            if ($item->isSoldOut()) {
                throw ValidationException::withMessages(["$field.$i" => "{$item->name} sedang habis. Hapus dari pesanan, lalu kirim lagi."]);
            }
            $chosen = $this->options($item, array_map('intval', $line['option_ids'] ?? []), "$field.$i");
            $note = trim((string) ($line['note'] ?? ''));

            $rows[] = [
                'menu_item_id' => $item->id,
                'odoo_product_id' => $item->odoo_product_id,
                'uuid' => (string) Str::uuid(),
                'name' => $item->name,
                'qty' => (int) $line['qty'],
                'ordered_qty' => (int) $line['qty'],
                'price' => Money::clean((float) $item->price + array_sum(array_column($chosen, 'price_extra'))),
                'display_price' => Money::clean((float) $item->display_price + array_sum(array_column($chosen, 'display_extra'))),
                'options' => $chosen,
                'note' => $note === '' ? null : $note,
                // The kitchen or bar screen it goes to once confirmed; later changes to the category do not move it.
                'station' => $item->category?->station ?? 'dapur',
            ];
        }

        return $rows;
    }

    /**
     * How far the phone is from the outlet, and how precise its reading was (meters), when the outlet checks.
     * Part of the reading's uncertainty counts in the guest's favour, so a phone at a table near the edge is not
     * refused for a weak GPS fix; a reading that could be anywhere in town is refused.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function nearby(Outlet $outlet, ?array $location): array
    {
        if (! $outlet->checksOrderLocation()) {
            return [null, null];
        }
        if (! $location) {
            throw ValidationException::withMessages(['location' => "Untuk memesan dari meja, izinkan HP membagikan lokasi agar kami tahu Anda di {$outlet->name}. Atau panggil pelayan."]);
        }

        $accuracy = (float) $location['accuracy'];
        if ($accuracy > config('ordering.max_accuracy_m')) {
            throw ValidationException::withMessages(['location' => 'Lokasi HP kurang tepat. Nyalakan lokasi akurat (GPS), lalu kirim lagi.']);
        }
        $distance = Geo::meters($outlet->latitude, $outlet->longitude, (float) $location['lat'], (float) $location['lng']);
        $radius = $outlet->order_radius_m ?: config('ordering.radius_m');
        if ($distance - min($accuracy, config('ordering.accuracy_credit_m')) > $radius) {
            throw ValidationException::withMessages(['location' => "Pesanan dari meja hanya bisa dikirim di {$outlet->name}. Lokasi HP Anda sekitar ".Geo::readable($distance).' dari outlet.']);
        }

        return [(int) round($distance), (int) round($accuracy)];
    }

    /**
     * The tenant's guest with this phone number, made on their first order. The name follows the latest order;
     * agreeing to promotions is kept once given and only the guest's own later "no" withdraws it.
     *
     * @param  array{name: string, phone: string, consent?: bool}  $guest
     */
    private function customer(DiningTable $table, array $guest): Customer
    {
        $customer = Customer::firstOrNew(['phone' => $guest['phone']], ['first_outlet_id' => $table->outlet_id]);
        $customer->name = $guest['name'];
        $customer->last_order_at = now();
        if (array_key_exists('consent', $guest)) {
            $customer->marketing_consent_at = $guest['consent'] ? ($customer->marketing_consent_at ?? now()) : null;
        }
        $customer->save();

        return $customer;
    }

    /** The order this phone already sent with that ref, if any. A ref sent from another table is refused. */
    private function sent(DiningTable $table, string $clientRef): ?GuestOrder
    {
        $order = GuestOrder::where('client_ref', $clientRef)->first();
        if ($order && $order->dining_table_id !== $table->id) {
            throw ValidationException::withMessages(['order' => 'Pesanan ini sudah terkirim dari meja lain.']);
        }

        return $order;
    }

    /**
     * The option values chosen for one dish, checked against what the menu offers: exactly one value for a
     * single-choice option (doneness, sauce), any number for a multi-choice one, nothing the dish does not have.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array{name: string, value_id: int, value: string, price_extra: int|float, display_extra: int|float}>
     */
    private function options(MenuItem $item, array $ids, string $line): array
    {
        $ids = array_values(array_unique($ids));
        $chosen = [];
        $known = [];
        foreach ($item->options ?? [] as $option) {
            $picked = array_values(array_filter($option['values'], fn ($v) => in_array((int) $v['id'], $ids, true)));
            $known = [...$known, ...array_map(fn ($v) => (int) $v['id'], $option['values'])];
            if (($option['display_type'] ?? 'radio') !== 'multi' && count($picked) !== 1) {
                throw ValidationException::withMessages([$line => "Pilih satu {$option['name']} untuk {$item->name}."]);
            }
            foreach ($picked as $v) {
                $chosen[] = [
                    'name' => $option['name'],
                    'value_id' => (int) $v['id'],
                    'value' => $v['name'],
                    'price_extra' => Money::clean((float) $v['price_extra']),
                    'display_extra' => Money::clean((float) $v['display_extra']),
                ];
            }
        }
        if (array_diff($ids, $known)) {
            throw ValidationException::withMessages([$line => "Pilihan untuk {$item->name} sudah berubah. Pilih ulang, lalu kirim lagi."]);
        }

        return $chosen;
    }
}
