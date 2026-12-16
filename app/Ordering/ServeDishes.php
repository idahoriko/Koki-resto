<?php

namespace App\Ordering;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\Outlet;
use App\Models\StaffMember;
use App\Models\Submission;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Diantar" on the Siap saji screen: a waiter took dishes out of the kitchen or bar to the table. Served dishes reach
 * the cashier: for an order billed by hand (GuestOrder::manual_bill), the cashier's recap (CashierRecap); otherwise one
 * queued table bill per order (Submission table_bill, sent by PushSubmissionToOdoo after
 * config('ordering.bill_delay_seconds')). Both cashiers see the same thing: what is on the table.
 *
 * A wrong tap is put back for UNDO_MINUTES, until the dish is on the Odoo bill or entered at the cashier.
 */
class ServeDishes
{
    /** How long a dish marked served can still be put back on the screen. */
    public const UNDO_MINUTES = 30;

    /**
     * Dishes of the outlet's confirmed orders that are out of the kitchen or bar and not served yet. With printed
     * kitchen tickets (GuestOrder::kitchen_tickets) nobody marks a dish out: it waits here from confirmation.
     */
    public static function waiting(Outlet $outlet): Builder
    {
        return GuestOrderLine::query()->whereNull('served_at')->whereNull('cancelled_at')->where('qty', '>', 0)
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $outlet->id)->where('status', GuestOrder::CONFIRMED))
            ->where(fn ($q) => $q->whereNotNull('prepared_at')->orWhereHas('order', fn ($o) => $o->where('kitchen_tickets', true)));
    }

    /** "Sedang dibuat": a dish of a printed ticket the kitchen or bar is still making, as far as the app knows. */
    public static function making(GuestOrderLine $line): bool
    {
        return $line->prepared_at === null;
    }

    /**
     * @param  array<int, int>  $ids
     * @return Collection<int, GuestOrderLine> the dishes marked served (none: already served, not out, or not the outlet's)
     */
    public function serve(Outlet $outlet, StaffMember $staff, array $ids): Collection
    {
        return DB::transaction(function () use ($outlet, $staff, $ids) {
            $lines = self::waiting($outlet)->with('order.table')->whereIn('id', $ids)->lockForUpdate()->get();
            if ($lines->isEmpty()) {
                return $lines;
            }
            // A dish of a printed ticket counts as out of the kitchen when it is served.
            GuestOrderLine::whereIn('id', $lines->modelKeys())->whereNull('prepared_at')->update(['prepared_at' => now()]);
            GuestOrderLine::whereIn('id', $lines->modelKeys())->whereNull('served_at')
                ->update(['served_at' => now(), 'served_by' => $staff->id]);

            // Outlets without an Odoo restaurant cashier serve without a bill; orders billed by hand are on the
            // cashier's recap from now on.
            if (! $outlet->odoo_pos_config_id) {
                return $lines;
            }
            foreach ($lines->reject(fn (GuestOrderLine $l) => $l->order->manual_bill)->groupBy('guest_order_id') as $group) {
                $submission = Submission::create([
                    'outlet_id' => $outlet->id,
                    'staff_member_id' => $staff->id,
                    'type' => SubmissionType::TableBill,
                    'status' => SubmissionStatus::Pending,
                    'client_ref' => (string) Str::uuid(),
                    'payload' => [
                        'guest_order_id' => $group->first()->guest_order_id,
                        'table' => $group->first()->order->place(),
                        'summary' => $group->map(fn (GuestOrderLine $l) => "{$l->qty}× {$l->name}")->implode(', '),
                        'line_ids' => $group->modelKeys(),
                    ],
                ]);
                GuestOrderLine::whereIn('id', $group->modelKeys())->update(['bill_submission_id' => $submission->id]);
                PushSubmissionToOdoo::dispatch($submission->id)->delay(now()->addSeconds(config('ordering.bill_delay_seconds')))->afterCommit();
            }

            return $lines;
        });
    }

    /**
     * Puts served dishes back on the Siap saji screen: a table bill not sent yet is cancelled; a dish on the Odoo bill
     * or entered at the cashier stays served.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, GuestOrderLine>|string the dishes put back, or why none
     */
    public function back(Outlet $outlet, array $ids): Collection|string
    {
        $lines = GuestOrderLine::with('order.table')->whereIn('id', $ids)->whereNotNull('served_at')
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $outlet->id))->get();
        if ($lines->isEmpty()) {
            return 'Menu itu belum diantar atau bukan untuk outlet ini.';
        }
        $recent = $lines->filter(fn (GuestOrderLine $l) => $l->served_at->gte(now()->subMinutes(self::UNDO_MINUTES)));
        if ($recent->isEmpty()) {
            return 'Menu itu sudah terlalu lama diantar untuk dikembalikan.';
        }

        $back = DB::transaction(function () use ($recent) {
            $bills = Submission::whereIn('id', $recent->pluck('bill_submission_id')->filter()->unique())->lockForUpdate()->get()->keyBy('id');
            $back = $recent->filter(fn (GuestOrderLine $l) => ! $l->billed_at && (int) $l->cashier_qty === 0
                && (! $l->bill_submission_id || in_array($bills[$l->bill_submission_id]?->status, [SubmissionStatus::Pending, SubmissionStatus::Failed], true)));
            foreach ($back->pluck('bill_submission_id')->filter()->unique() as $id) {
                $rest = GuestOrderLine::where('bill_submission_id', $id)->whereNotIn('id', $back->modelKeys())->exists();
                if (! $rest) {
                    $bills[$id]->forceFill(['status' => SubmissionStatus::Rejected, 'decision_note' => 'Dikembalikan ke Siap saji sebelum masuk tagihan.'])->save();
                }
            }
            GuestOrderLine::whereIn('id', $back->modelKeys())->update(['served_at' => null, 'served_by' => null, 'bill_submission_id' => null]);

            return $back;
        });

        return $back->isEmpty() ? 'Menu itu sudah masuk kasir. Hapus dari tagihan di kasir bila perlu.' : $back;
    }

    /** Whether a served dish can no longer be put back, and why, as the screen says it ("Masuk tagihan"). */
    public static function locked(GuestOrderLine $line): ?string
    {
        if ($line->billed_at) {
            return 'Masuk tagihan';
        }

        return (int) $line->cashier_qty > 0 ? 'Sudah di kasir' : null;
    }

    /** "Meja 5: 2× Sirloin Wagyu, 1× Teh diantar." per table. */
    public static function summary(Collection $lines, string $what): string
    {
        return $lines->groupBy(fn (GuestOrderLine $l) => $l->order->place())
            ->map(fn ($group, $table) => "{$table}: ".$group->map(fn (GuestOrderLine $l) => "{$l->qty}× {$l->name}")->implode(', ')." {$what}.")
            ->implode(' ');
    }
}
