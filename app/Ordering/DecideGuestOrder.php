<?php

namespace App\Ordering;

use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\StaffMember;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The service station's answer to a guest order, after checking with the guest at the table: confirm it for the
 * kitchen, with the changes agreed at the table (more or fewer portions, a dish removed, dishes added), or refuse it
 * with a reason the guest sees. Added dishes are priced from the menu like the guest's own. The row is locked so two staff never decide the same order twice.
 */
class DecideGuestOrder
{
    /**
     * @param  array<int, array{id: int, qty: int, note?: ?string}>  $changes  lines whose confirmed portions differ (0 removes
     *                                                                         the line), or that get the waiter's note where the guest wrote none
     * @param  array<int, array{item_id: int, qty: int, option_ids?: array<int, int>, note?: ?string}>  $added  dishes the waiter adds
     * @param  int|null  $revision  the version of the order the waiter saw; a guest's edit since then stops the confirmation
     * @param  string|int|null  $bill  which bill of the table it goes on (TableOccupancy::assign): the table's bill by default
     * @return string|null why nothing was done (already decided), or null when confirmed
     */
    public function confirm(GuestOrder $order, StaffMember $staff, array $changes, array $added = [], ?int $revision = null, string|int|null $bill = null): ?string
    {
        $newRows = $added ? app(PlaceGuestOrder::class)->rows($order->outlet_id, $added, 'added', $order->channel) : [];

        return DB::transaction(function () use ($order, $staff, $changes, $newRows, $revision, $bill) {
            $order = GuestOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== GuestOrder::WAITING) {
                return $this->already($order);
            }
            if ($revision !== null && $order->revision !== $revision) {
                throw ValidationException::withMessages(['revision' => 'Tamu baru saja mengubah pesanan ini. Periksa lagi pesanan terbaru, lalu konfirmasi.']);
            }

            $lines = $order->lines()->get()->keyBy('id');
            foreach (array_values($changes) as $i => $change) {
                $line = $lines[(int) $change['id']] ?? throw ValidationException::withMessages(["lines.$i" => 'Baris ini bukan bagian dari pesanan ini. Muat ulang layar.']);
                $qty = (int) $change['qty'];
                if ($qty > PlaceGuestOrder::MAX_QTY) {
                    throw ValidationException::withMessages(["lines.$i" => 'Paling banyak '.PlaceGuestOrder::MAX_QTY.' porsi per menu.']);
                }
                $line->qty = $qty;
                $note = trim((string) ($change['note'] ?? ''));
                if ($note !== '' && $note !== $line->note) {
                    // The waiter adds what the guest told them at the table; the guest's own words stay as written.
                    if (filled($line->note)) {
                        throw ValidationException::withMessages(["lines.$i" => 'Menu ini sudah punya catatan dari tamu.']);
                    }
                    $line->note = $note;
                }
            }
            foreach ($newRows as $row) {
                // ordered_qty 0: the guest did not order it; the waiter added it at the table.
                $lines->push(new GuestOrderLine(['guest_order_id' => $order->id, ...$row, 'ordered_qty' => 0, 'added_by' => $staff->id]));
            }
            $kept = $lines->filter(fn (GuestOrderLine $l) => $l->qty > 0);
            if ($kept->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Semua menu dihapus. Pakai Tolak bila tamu membatalkan pesanan.']);
            }

            foreach ($lines as $line) {
                if ($line->qty > 0) {
                    $line->save();
                } elseif ($line->exists) {
                    $line->delete();
                }
            }
            $order->forceFill([
                'status' => GuestOrder::CONFIRMED,
                // Fixed now: an order confirmed while the cashier copies orders by hand stays with the cashier.
                'manual_bill' => ! $order->outlet->billsToOdoo(),
                // Fixed now too: the kitchen and bar get printed tickets instead of the screens.
                'kitchen_tickets' => (bool) $order->outlet->kitchen_tickets,
                // The table is taken from now until its bills are paid; this order joins one of them.
                'table_bill_id' => app(TableOccupancy::class)->assign($order, $bill)->id,
                'decided_by' => $staff->id,
                'decided_at' => now(),
                'item_count' => $kept->sum('qty'),
                'total' => Money::clean($kept->sum(fn (GuestOrderLine $l) => $l->display_price * $l->qty)),
            ])->save();
            if ($order->kitchen_tickets) {
                app(KitchenTickets::class)->confirmed($order);
            }

            return null;
        });
    }

    /** @return string|null why nothing was done (already decided), or null when refused */
    public function reject(GuestOrder $order, StaffMember $staff, string $reason): ?string
    {
        return DB::transaction(function () use ($order, $staff, $reason) {
            $order = GuestOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== GuestOrder::WAITING) {
                return $this->already($order);
            }

            $order->forceFill([
                'status' => GuestOrder::REJECTED,
                'decided_by' => $staff->id,
                'decided_at' => now(),
                'decision_note' => $reason,
            ])->save();
            // On the cancellations report with the other cancellations.
            app(CancelGuestOrder::class)->recordRefusal($order, $staff, $reason);

            return null;
        });
    }

    private function already(GuestOrder $order): string
    {
        $what = match ($order->status) {
            GuestOrder::CONFIRMED => 'dikonfirmasi',
            GuestOrder::CANCELLED => 'dibatalkan tamu',
            default => 'ditolak',
        };
        $who = $order->decidedBy?->name;

        return "Pesanan {$order->place()} sudah {$what}".($who ? " oleh {$who}" : '').'.';
    }
}
