<?php

namespace App\Ordering;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\Outlet;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Models\TableBill;
use App\Models\TableSession;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tables in use. A table is taken from its first confirmed order until every bill is paid (the cashier marks it), the
 * guests moved to another table, or the outlet's manager unlocked it with their PIN. While taken:
 * - new orders at the table (other guests with their own name and number too) stay separate orders, but go on the
 *   table's bill when confirmed, unless the waiter splits them onto a bill of their own (BILL_NEW) or an earlier
 *   split bill; each bill is one Odoo POS order, or one bill on the cashier's recap;
 * - the table cannot take guests moved from another table.
 */
class TableOccupancy
{
    /** The waiter's choice at confirmation: the table's bill (default), or a new bill for guests paying apart. */
    public const BILL_JOIN = 'gabung';

    public const BILL_NEW = 'pisah';

    public function openSession(DiningTable $table): ?TableSession
    {
        return TableSession::where('dining_table_id', $table->id)->open()->latest('id')->first();
    }

    /**
     * The bill a confirmed order goes on, opening the table when it is free. Call inside the confirming transaction.
     *
     * @param  string|int|null  $choice  BILL_JOIN, BILL_NEW, or the id of an unpaid bill of the table
     */
    public function assign(GuestOrder $order, string|int|null $choice): TableBill
    {
        // One open session per table, also when two waiters confirm at once.
        $table = DiningTable::whereKey($order->dining_table_id)->lockForUpdate()->first();
        if ($table?->takeaway) {
            // Take away: every order is a bill of its own, open until the cashier marks it paid.
            return $this->newBill(TableSession::create(['outlet_id' => $order->outlet_id, 'dining_table_id' => $table->id, 'opened_at' => now()]));
        }
        $session = TableSession::where('dining_table_id', $order->dining_table_id)->open()->lockForUpdate()->latest('id')->first();
        if (! $session) {
            $session = TableSession::create(['outlet_id' => $order->outlet_id, 'dining_table_id' => $order->dining_table_id, 'opened_at' => now()]);

            return $this->newBill($session);
        }

        $unpaid = $session->bills()->whereNull('paid_at')->get();
        if ($choice === self::BILL_NEW || $unpaid->isEmpty()) {
            return $this->newBill($session);
        }
        if ($choice !== null && $choice !== self::BILL_JOIN) {
            return $unpaid->first(fn (TableBill $b) => (string) $b->id === (string) $choice)
                ?? throw ValidationException::withMessages(['bill' => 'Tagihan itu sudah dibayar atau bukan tagihan meja ini. Muat ulang layar.']);
        }

        return $unpaid->first();
    }

    /** The cashier took payment for a bill; the table is free once every bill is paid. */
    public function pay(TableBill $bill, StaffMember $staff): string
    {
        return DB::transaction(function () use ($bill, $staff) {
            $bill = TableBill::with('session.table')->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            $table = $bill->session->table->label();
            if ($bill->paid_at) {
                return "{$table} {$bill->label()} sudah ditandai lunas.";
            }
            $bill->forceFill(['paid_at' => now(), 'paid_by' => $staff->id])->save();

            $session = $bill->session;
            if ($session->closed_at === null && ! $session->bills()->whereNull('paid_at')->exists()) {
                $session->forceFill(['closed_at' => now(), 'close_reason' => TableSession::PAID, 'closed_by' => $staff->id])->save();

                return "{$table} lunas. Meja bisa dipakai tamu berikutnya.";
            }

            return "{$table} {$bill->label()} lunas.";
        });
    }

    /**
     * Guests moved to a free table: some bills, or all of them (then the orders still waiting at the table go too,
     * and the old table is free). Bills already in the Odoo cashier follow through a queued table_move.
     *
     * @param  array<int, int>|null  $billIds  null moves every unpaid bill
     */
    public function move(TableSession $session, ?array $billIds, DiningTable $target, StaffMember $staff): string
    {
        return DB::transaction(function () use ($session, $billIds, $target, $staff) {
            $session = TableSession::with('table')->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($session->closed_at) {
                throw ValidationException::withMessages(['session' => 'Meja itu sudah tidak terisi. Muat ulang layar.']);
            }
            $target = DiningTable::whereKey($target->id)->lockForUpdate()->firstOrFail();
            if ($session->table->takeaway) {
                throw ValidationException::withMessages(['session' => 'Pesanan take away tidak punya meja untuk dipindah.']);
            }
            if ($target->id === $session->dining_table_id || $target->outlet_id !== $session->outlet_id || ! $target->active || $target->takeaway) {
                throw ValidationException::withMessages(['table' => 'Pilih meja lain yang aktif di outlet ini.']);
            }
            if (TableSession::where('dining_table_id', $target->id)->open()->exists()) {
                throw ValidationException::withMessages(['table' => "{$target->label()} sedang terisi. Pilih meja kosong."]);
            }
            if (GuestOrder::where('dining_table_id', $target->id)->where('status', GuestOrder::WAITING)->exists()) {
                throw ValidationException::withMessages(['table' => "{$target->label()} punya pesanan yang menunggu konfirmasi. Pilih meja lain."]);
            }

            $unpaid = $session->bills()->whereNull('paid_at')->get();
            $moving = $billIds === null ? $unpaid : $unpaid->whereIn('id', $billIds)->values();
            if ($moving->isEmpty() || ($billIds !== null && $moving->count() !== count(array_unique($billIds)))) {
                throw ValidationException::withMessages(['bills' => 'Pilih tagihan yang belum dibayar. Muat ulang layar.']);
            }
            $whole = $moving->count() === $unpaid->count();

            $from = $session->table;
            $newSession = TableSession::create(['outlet_id' => $session->outlet_id, 'dining_table_id' => $target->id, 'opened_at' => now()]);
            $moving->values()->each(fn (TableBill $bill, int $i) => $bill->forceFill(['table_session_id' => $newSession->id, 'number' => $i + 1])->save());

            $orders = GuestOrder::whereIn('table_bill_id', $moving->modelKeys());
            if ($whole) {
                // The guests take their orders still waiting for a waiter with them.
                $orders->orWhere(fn ($q) => $q->where('dining_table_id', $from->id)->where('status', GuestOrder::WAITING));
            }
            foreach ($orders->get() as $order) {
                $order->forceFill(['ordered_table_id' => $order->ordered_table_id ?? $order->dining_table_id, 'dining_table_id' => $target->id])->save();
            }

            if ($whole) {
                $session->forceFill(['closed_at' => now(), 'close_reason' => TableSession::MOVED, 'closed_by' => $staff->id,
                    'close_note' => "Pindah ke {$target->label()}"])->save();
            } else {
                // The bills that stay keep their order, from 1.
                $session->bills()->whereNull('paid_at')->get()->values()
                    ->each(fn (TableBill $bill, int $i) => $bill->forceFill(['number' => $i + 1])->save());
            }

            $inOdoo = $moving->filter(fn (TableBill $b) => $b->odoo_order_uuid !== null);
            if ($inOdoo->isNotEmpty()) {
                $submission = Submission::create([
                    'outlet_id' => $session->outlet_id,
                    'staff_member_id' => $staff->id,
                    'type' => SubmissionType::TableMove,
                    'status' => SubmissionStatus::Pending,
                    'client_ref' => (string) Str::uuid(),
                    'payload' => [
                        'bill_ids' => $inOdoo->modelKeys(),
                        'from' => $from->label(),
                        'to' => $target->label(),
                        'dining_table_id' => $target->id,
                        'summary' => "{$from->label()} → {$target->label()}",
                        'moved_by' => $staff->name,
                    ],
                ]);
                PushSubmissionToOdoo::dispatch($submission->id)->afterCommit();
            }

            return $whole ? "Tamu {$from->label()} pindah ke {$target->label()}." : "{$moving->count()} tagihan {$from->label()} pindah ke {$target->label()}.";
        });
    }

    /** The outlet's manager frees a table whose bills are not all marked paid (paid elsewhere, guests left). */
    public function unlock(TableSession $session, StaffMember $staff, StaffMember $manager, string $reason): string
    {
        return DB::transaction(function () use ($session, $staff, $manager, $reason) {
            $session = TableSession::with('table')->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($session->closed_at) {
                return "{$session->table->label()} sudah tidak terisi.";
            }
            $session->forceFill(['closed_at' => now(), 'close_reason' => TableSession::UNLOCKED, 'closed_by' => $staff->id,
                'approved_by' => $manager->id, 'close_note' => $reason])->save();

            return "{$session->table->label()} dibuka oleh {$manager->name}. Meja bisa dipakai tamu berikutnya.";
        });
    }

    /**
     * The outlet's tables in use with their bills, for the staff screens, the longest in use first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tables(Outlet $outlet): array
    {
        $tz = config('app.display_timezone');

        return TableSession::with(['table', 'bills.orders.lines'])->where('outlet_id', $outlet->id)->open()->orderBy('opened_at')->get()
            ->map(fn (TableSession $s) => [
                'id' => $s->id,
                'table_id' => $s->dining_table_id,
                'table' => $s->table->label(),
                'takeaway' => $s->table->takeaway,
                'since' => $s->opened_at->timezone($tz)->format('H.i'),
                'bills' => $s->bills->map(function (TableBill $b) {
                    $orders = $b->orders->where('status', GuestOrder::CONFIRMED);
                    $lines = $orders->flatMap->lines->filter(fn (GuestOrderLine $l) => $l->qty > 0 && ! $l->cancelled_at);

                    return [
                        'id' => $b->id,
                        'label' => $b->label(),
                        'guests' => $orders->pluck('customer_name')->filter()->unique()->values()->all(),
                        'items' => (int) $lines->sum('qty'),
                        'total' => Money::clean($lines->sum(fn (GuestOrderLine $l) => $l->display_price * $l->qty)),
                        'paid' => $b->paid_at !== null,
                    ];
                })->values()->all(),
            ])->values()->all();
    }

    /** @return Collection<int, DiningTable> active tables of the outlet a party can move to */
    public function freeTables(Outlet $outlet): Collection
    {
        $taken = TableSession::where('outlet_id', $outlet->id)->open()->pluck('dining_table_id');

        return DiningTable::seated()->where('outlet_id', $outlet->id)->where('active', true)->whereNotIn('id', $taken)->orderBy('number')->get();
    }

    private function newBill(TableSession $session): TableBill
    {
        return TableBill::create([
            'outlet_id' => $session->outlet_id,
            'table_session_id' => $session->id,
            'number' => (int) $session->bills()->max('number') + 1,
            'uuid' => (string) Str::uuid(),
        ]);
    }
}
