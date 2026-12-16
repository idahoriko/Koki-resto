<?php

namespace App\Ordering;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\GuestOrder;
use App\Models\GuestOrderCancellation;
use App\Models\GuestOrderLine;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who may cancel what, by the stage of the order, and the record of every cancellation for the report:
 * - the guest cancels the whole order while it waits for the service station (it has not reached the kitchen);
 * - the service station's refusal of a waiting order is recorded too (DecideGuestOrder);
 * - once confirmed, only the kitchen or bar (staff roles in KITCHEN_ROLES) cancels portions of a dish not out yet;
 * - once out of the kitchen or on the table's bill, staff cancel portions with the PIN of the outlet's manager (role
 *   lead): a table bill void (Submission table_bill_void) removes them from the Odoo bill and leaves a note there. For
 *   an order billed by hand (GuestOrder::manual_bill) nothing goes to Odoo: the cashier's recap asks the cashier to
 *   remove them. A dish out but not served yet is on no bill: only the app's record changes.
 * Rows are locked so a cancellation never races a confirmation or a dish marked out.
 */
class CancelGuestOrder
{
    /** Staff roles allowed to cancel a dish once it is in the kitchen or bar. */
    public const KITCHEN_ROLES = ['kitchen', 'bar', 'lead'];

    public const KITCHEN_REASONS = ['Bahan habis', 'Tamu batal', 'Salah pesanan'];

    /** Staff role whose PIN approves a cancellation on the bill. */
    public const MANAGER_ROLE = StaffMember::MANAGER_ROLE;

    public const CASHIER_REASONS = ['Tamu batal', 'Salah input', 'Komplain rasa'];

    /** @return string|null why not (already in the kitchen), or null when cancelled */
    public function byGuest(GuestOrder $order): ?string
    {
        return DB::transaction(function () use ($order) {
            $order = GuestOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === GuestOrder::CANCELLED) {
                return null;
            }
            if ($order->status !== GuestOrder::WAITING) {
                return $order->status === GuestOrder::REJECTED
                    ? 'Pesanan ini sudah ditolak pelayan.'
                    : 'Pesanan sudah masuk dapur. Untuk membatalkan, panggil pelayan.';
            }

            $order->forceFill(['status' => GuestOrder::CANCELLED, 'decided_at' => now(), 'decision_note' => 'Dibatalkan tamu'])->save();
            foreach ($order->lines as $line) {
                $this->record($line, 'tamu', $line->qty, 'Dibatalkan tamu sebelum dikonfirmasi');
            }

            return null;
        });
    }

    /** The service station refused a waiting order (inside DecideGuestOrder's transaction). */
    public function recordRefusal(GuestOrder $order, StaffMember $staff, string $reason): void
    {
        foreach ($order->lines as $line) {
            $this->record($line, 'pelayan', $line->qty, $reason, $staff);
        }
    }

    /**
     * Portions of a dish the kitchen or bar will not make (ran out, the guest changed their mind). The dish leaves the
     * screen once every portion is cancelled; the order's total follows; nothing of it reaches the bill.
     *
     * @return string|null why not, or null when cancelled
     */
    public function inKitchen(GuestOrderLine $line, StaffMember $staff, int $qty, string $reason): ?string
    {
        if (! in_array($staff->role, self::KITCHEN_ROLES, true)) {
            return 'Pembatalan di dapur hanya oleh koki atau bartender.';
        }

        return DB::transaction(function () use ($line, $staff, $qty, $reason) {
            $line = GuestOrderLine::whereKey($line->id)->lockForUpdate()->firstOrFail();
            $order = GuestOrder::whereKey($line->guest_order_id)->lockForUpdate()->firstOrFail();
            if ($order->status !== GuestOrder::CONFIRMED || $line->prepared_at || $line->cancelled_at) {
                return 'Menu itu sudah keluar, sudah dibatalkan, atau belum masuk dapur.';
            }
            if ($qty > $line->qty) {
                return "Paling banyak {$line->qty} porsi {$line->name} yang bisa dibatalkan.";
            }

            $this->record($line, 'dapur', $qty, $reason, $staff);
            app(KitchenTickets::class)->cancelled($line->setRelation('order', $order), $qty, $reason);
            $line->qty -= $qty;
            if ($line->qty === 0) {
                $line->cancelled_at = now();
            }
            $line->save();
            $this->retotal($order);

            return null;
        });
    }

    /**
     * Portions of a printed ticket's dish not served yet (GuestOrder::kitchen_tickets), cancelled at the service station
     * with the PIN of the outlet's manager, the caller checked: there is no kitchen screen to cancel from. The station
     * gets a cancel ticket; nothing of it reaches the bill.
     *
     * @return string|null why not, or null when cancelled
     */
    public function beforeServed(GuestOrderLine $line, StaffMember $staff, StaffMember $manager, int $qty, string $reason): ?string
    {
        return DB::transaction(function () use ($line, $staff, $manager, $qty, $reason) {
            $line = GuestOrderLine::with('order.table')->whereKey($line->id)->lockForUpdate()->firstOrFail();
            if (! self::ticketUnserved($line)) {
                return 'Menu itu sudah diantar, sudah dibatalkan, atau bukan pesanan bertiket.';
            }
            if ($qty > $line->qty) {
                return "Paling banyak {$line->qty} porsi {$line->name} yang bisa dibatalkan.";
            }

            $this->record($line, 'dapur', $qty, $reason, $staff, $manager);
            app(KitchenTickets::class)->cancelled($line, $qty, $reason);
            $this->lower($line, $qty);

            return null;
        });
    }

    /** A dish of a printed ticket still being made: confirmed, not out, not served, not cancelled. */
    public static function ticketUnserved(GuestOrderLine $line): bool
    {
        return $line->order->kitchen_tickets && $line->order->status === GuestOrder::CONFIRMED
            && $line->qty > 0 && $line->cancelled_at === null && $line->served_at === null && $line->prepared_at === null;
    }

    /**
     * Portions already on the table's bill, approved by a manager whose PIN the caller checked. The app's record and
     * the order's total change now; the Odoo bill follows through the queued void, which fails visibly if the bill
     * was paid meanwhile.
     *
     * @return string|null why not, or null when queued
     */
    public function atCashier(GuestOrderLine $line, StaffMember $staff, StaffMember $manager, int $qty, string $reason): ?string
    {
        return DB::transaction(function () use ($line, $staff, $manager, $qty, $reason) {
            $line = GuestOrderLine::with('order.table')->whereKey($line->id)->lockForUpdate()->firstOrFail();
            if (! $line->onBill()) {
                return 'Menu itu belum masuk tagihan kasir, atau sudah dibatalkan.';
            }
            if ($qty > $line->qty) {
                return "Paling banyak {$line->qty} porsi {$line->name} yang bisa dibatalkan.";
            }

            // Billed by hand, or not on the Odoo bill yet (out of the kitchen, not served): nothing to remove in Odoo.
            if ($line->order->manual_bill || $line->billed_at === null) {
                $this->record($line, 'kasir', $qty, $reason, $staff, $manager);
                $this->lower($line, $qty);

                return null;
            }

            $submission = Submission::create([
                'outlet_id' => $line->order->outlet_id,
                'staff_member_id' => $staff->id,
                'type' => SubmissionType::TableBillVoid,
                'status' => SubmissionStatus::Pending,
                'client_ref' => (string) Str::uuid(),
                'payload' => [
                    'guest_order_id' => $line->guest_order_id,
                    'line_id' => $line->id,
                    'qty' => $qty,
                    'reason' => $reason,
                    'table' => $line->order->place(),
                    'summary' => "{$qty}× {$line->name}",
                    'requested_by' => $staff->name,
                    'approved_by' => $manager->name,
                ],
            ]);
            $this->record($line, 'kasir', $qty, $reason, $staff, $manager, $submission->id);
            $this->lower($line, $qty);
            PushSubmissionToOdoo::dispatch($submission->id)->afterCommit();

            return null;
        });
    }

    /**
     * Portions the Odoo cashier removed from the bill without the app (CheckTableBills): on the report, unapproved.
     */
    public function goneFromOdoo(GuestOrderLine $line, int $qty, string $reason): void
    {
        DB::transaction(function () use ($line, $qty, $reason) {
            $line = GuestOrderLine::with('order')->whereKey($line->id)->lockForUpdate()->firstOrFail();
            $qty = min($qty, $line->qty);
            if ($qty <= 0) {
                return;
            }
            $this->record($line, 'kasir_odoo', $qty, $reason);
            $line->qty -= $qty;
            if ($line->qty === 0) {
                $line->cancelled_at = now();
            }
            $line->save();
            $this->retotal(GuestOrder::whereKey($line->guest_order_id)->lockForUpdate()->firstOrFail());
        });
    }

    private function record(GuestOrderLine $line, string $stage, int $qty, string $reason, ?StaffMember $by = null, ?StaffMember $approvedBy = null, ?string $submissionId = null): void
    {
        GuestOrderCancellation::create([
            'outlet_id' => $line->order->outlet_id,
            'guest_order_id' => $line->guest_order_id,
            'guest_order_line_id' => $line->id,
            'stage' => $stage,
            'name' => $line->name,
            'qty' => $qty,
            'value' => Money::clean($line->display_price * $qty),
            'reason' => $reason,
            'cancelled_by' => $by?->id,
            'approved_by' => $approvedBy?->id,
            'submission_id' => $submissionId,
            'happened_at' => now(),
        ]);
    }

    /** Fewer portions of the dish (none left: cancelled), and the order's total after. */
    private function lower(GuestOrderLine $line, int $qty): void
    {
        $line->qty -= $qty;
        if ($line->qty === 0) {
            $line->cancelled_at = now();
        }
        $line->save();
        $this->retotal(GuestOrder::whereKey($line->guest_order_id)->lockForUpdate()->firstOrFail());
    }

    /** item_count and total from the portions still ordered. */
    private function retotal(GuestOrder $order): void
    {
        $lines = $order->lines()->get();
        $order->forceFill([
            'item_count' => $lines->sum('qty'),
            'total' => Money::clean($lines->sum(fn (GuestOrderLine $l) => $l->display_price * $l->qty)),
        ])->save();
    }
}
