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
 * kitchen (with fewer portions when the guest changed their mind or a dish ran out), or refuse it with a reason the
 * guest sees. The row is locked so two staff never decide the same order twice.
 */
class DecideGuestOrder
{
    /**
     * @param  array<int, array{id: int, qty: int}>  $changes  lines whose confirmed portions differ; 0 removes the line
     * @return string|null why nothing was done (already decided), or null when confirmed
     */
    public function confirm(GuestOrder $order, StaffMember $staff, array $changes): ?string
    {
        return DB::transaction(function () use ($order, $staff, $changes) {
            $order = GuestOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== GuestOrder::WAITING) {
                return $this->already($order);
            }

            $lines = $order->lines()->get()->keyBy('id');
            foreach (array_values($changes) as $i => $change) {
                $line = $lines[(int) $change['id']] ?? throw ValidationException::withMessages(["lines.$i" => 'Baris ini bukan bagian dari pesanan ini. Muat ulang layar.']);
                $qty = (int) $change['qty'];
                if ($qty > $line->qty) {
                    throw ValidationException::withMessages(["lines.$i" => "{$line->name} tidak bisa lebih dari pesanan tamu ({$line->qty}). Tambahan dipesan lagi lewat QR atau kasir."]);
                }
                $line->qty = $qty;
            }
            $kept = $lines->filter(fn (GuestOrderLine $l) => $l->qty > 0);
            if ($kept->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Semua menu dihapus. Pakai Tolak bila tamu membatalkan pesanan.']);
            }

            foreach ($lines as $line) {
                $line->qty > 0 ? $line->save() : $line->delete();
            }
            $order->forceFill([
                'status' => GuestOrder::CONFIRMED,
                // Fixed now: an order confirmed while the cashier copies orders by hand stays with the cashier.
                'manual_bill' => ! $order->outlet->billsToOdoo(),
                'decided_by' => $staff->id,
                'decided_at' => now(),
                'item_count' => $kept->sum('qty'),
                'total' => Money::clean($kept->sum(fn (GuestOrderLine $l) => $l->display_price * $l->qty)),
            ])->save();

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

        return "Pesanan {$order->table->label()} sudah {$what}".($who ? " oleh {$who}" : '').'.';
    }
}
