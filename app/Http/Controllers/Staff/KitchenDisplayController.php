<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Jobs\PushSubmissionToOdoo;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Submission;
use App\Ordering\CancelGuestOrder;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The kitchen and bar screens (POS phase P4): dishes of guest orders the service station confirmed, for one station
 * (the menu category's when ordered), oldest first, until staff mark them out. A wrong tap can be put back for a
 * while. The outlet always comes from the device; who marked a dish out from the PIN session.
 *
 * Out dishes go on the table's bill in Odoo POS (P5): one queued table bill per order (Submission table_bill, sent by
 * PushSubmissionToOdoo after config('ordering.bill_delay_seconds')). Until it is sent, putting a dish back cancels
 * it; once on the bill, the cashier removes it there. Orders billed by hand (GuestOrder::manual_bill, while the
 * outlet's cashier is not on Odoo 20) get no bill: the cashier copies them from the cashier's recap.
 */
class KitchenDisplayController extends Controller
{
    /** How long a dish marked out can still be put back on the screen. */
    public const UNDO_MINUTES = 30;

    public function index(Request $request, string $station): Response
    {
        $device = $request->attributes->get('device');
        $tz = config('app.display_timezone');
        $waiting = fn ($q) => $q->where('station', $station)->whereNull('prepared_at')->whereNull('cancelled_at');
        $recent = fn ($q) => $q->where('station', $station)->where('prepared_at', '>=', now()->subMinutes(self::UNDO_MINUTES));

        return Inertia::render('staf/Layar', [
            'outlet' => $device->outlet->name,
            'staff' => $request->attributes->get('staff')->name,
            'station' => $station,
            'title' => 'Layar '.mb_strtolower(MenuCategory::STATION_LABELS[$station]),
            'undoMinutes' => self::UNDO_MINUTES,
            // The cashier copies orders by hand: nothing goes on an Odoo bill, so a dish can always be put back.
            'manualBilling' => ! $device->outlet->billsToOdoo(),
            'cancelReasons' => CancelGuestOrder::KITCHEN_REASONS,
            'canCancel' => in_array($request->attributes->get('staff')->role, CancelGuestOrder::KITCHEN_ROLES, true),
            'tickets' => fn () => GuestOrder::with(['table', 'decidedBy', 'lines' => $waiting])
                ->where('outlet_id', $device->outlet_id)->where('status', GuestOrder::CONFIRMED)
                ->whereHas('lines', $waiting)
                ->orderBy('decided_at')->orderBy('id')->limit(60)->get()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'table' => $o->table->label(),
                    'confirmed_at' => $o->decided_at->toIso8601String(),
                    'time' => $o->decided_at->timezone($tz)->format('H.i'),
                    'confirmed_by' => $o->decidedBy?->name,
                    'lines' => $o->lines->map(fn (GuestOrderLine $l) => [
                        'id' => $l->id,
                        'name' => $l->name,
                        'qty' => $l->qty,
                        'options' => array_map(fn ($opt) => $opt['value'], $l->options),
                        'note' => $l->note,
                    ]),
                ]),
            'done' => fn () => GuestOrder::with(['table', 'lines' => $recent])
                ->where('outlet_id', $device->outlet_id)
                ->whereHas('lines', $recent)
                ->get()
                ->sortByDesc(fn (GuestOrder $o) => $o->lines->max('prepared_at'))
                ->take(30)->values()
                ->map(fn (GuestOrder $o) => [
                    'id' => $o->id,
                    'table' => $o->table->label(),
                    'time' => $o->lines->max('prepared_at')->timezone($tz)->format('H.i'),
                    'lines' => $o->lines->map(fn (GuestOrderLine $l) => ['id' => $l->id, 'name' => $l->name, 'qty' => $l->qty]),
                    'billed' => $o->lines->every(fn (GuestOrderLine $l) => $l->billed_at !== null),
                ]),
        ]);
    }

    /** Dishes out of the kitchen or bar: they leave the screen and, later, go on the table's bill. */
    public function out(Request $request, string $station): RedirectResponse
    {
        $lines = $this->lines($request, $station)->whereNull('prepared_at')->whereNull('cancelled_at')
            ->whereHas('order', fn ($q) => $q->where('status', GuestOrder::CONFIRMED))->get();
        if ($lines->isEmpty()) {
            return back()->with('notice', 'Menu itu sudah keluar atau bukan untuk layar ini.');
        }

        $staff = $request->attributes->get('staff');
        $outlet = $request->attributes->get('device')->outlet;
        DB::transaction(function () use ($lines, $staff, $outlet) {
            GuestOrderLine::whereIn('id', $lines->modelKeys())->whereNull('prepared_at')
                ->update(['prepared_at' => now(), 'prepared_by' => $staff->id]);

            // Outlets without an Odoo restaurant cashier keep the dishes out without a bill; orders billed by hand
            // (GuestOrder::manual_bill) are on the cashier's recap since they were confirmed.
            if (! $outlet->odoo_pos_config_id) {
                return;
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
                        'table' => $group->first()->order->table->label(),
                        'summary' => $group->map(fn (GuestOrderLine $l) => "{$l->qty}× {$l->name}")->implode(', '),
                        'line_ids' => $group->modelKeys(),
                    ],
                ]);
                GuestOrderLine::whereIn('id', $group->modelKeys())->update(['bill_submission_id' => $submission->id]);
                PushSubmissionToOdoo::dispatch($submission->id)->delay(now()->addSeconds(config('ordering.bill_delay_seconds')))->afterCommit();
            }
        });

        return back()->with('notice', self::summary($lines, 'keluar'));
    }

    /**
     * Portions the kitchen or bar will not make (ran out, the guest changed their mind): only kitchen and bar staff,
     * only before the dish is out. "Habis" also marks the dish sold out for the rest of the day.
     */
    public function cancel(Request $request, string $station, CancelGuestOrder $cancel): RedirectResponse
    {
        $data = $request->validate([
            'line_id' => ['required', 'integer'],
            'qty' => ['required', 'integer', 'min:1', 'max:20'],
            'reason' => ['required', 'string', 'max:200'],
            'sold_out' => ['boolean'],
        ], ['reason.required' => 'Pilih atau tulis alasan membatalkan.']);
        $device = $request->attributes->get('device');
        $line = GuestOrderLine::with('order.table')->whereKey($data['line_id'])->where('station', $station)
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $device->outlet_id))->first();
        if (! $line) {
            return back()->with('notice', 'Menu itu bukan untuk layar ini.');
        }

        $why = $cancel->inKitchen($line, $request->attributes->get('staff'), (int) $data['qty'], $data['reason']);
        if ($why) {
            return back()->with('notice', $why);
        }
        if ($data['sold_out'] ?? false) {
            MenuItem::where('outlet_id', $device->outlet_id)->whereKey($line->menu_item_id)
                ->update(['sold_out_until' => now(config('app.display_timezone'))->endOfDay()->utc()]);
        }

        return back()->with('notice', "{$line->order->table->label()}: {$data['qty']}× {$line->name} dibatalkan ({$data['reason']})."
            .(($data['sold_out'] ?? false) ? ' Ditandai habis hari ini.' : ''));
    }

    /** A wrong tap: the dish goes back on the screen, for a while after it was marked out. */
    public function back(Request $request, string $station): RedirectResponse
    {
        $lines = $this->lines($request, $station)->whereNotNull('prepared_at')->get();
        if ($lines->isEmpty()) {
            return back()->with('notice', 'Menu itu belum keluar atau bukan untuk layar ini.');
        }
        $recent = $lines->filter(fn (GuestOrderLine $l) => $l->prepared_at->gte(now()->subMinutes(self::UNDO_MINUTES)));
        if ($recent->isEmpty()) {
            return back()->with('notice', 'Menu itu sudah terlalu lama keluar untuk dikembalikan.');
        }

        $back = DB::transaction(function () use ($recent) {
            // A table bill not sent yet is cancelled; one being sent or sent stays, and so does its dish.
            $bills = Submission::whereIn('id', $recent->pluck('bill_submission_id')->filter()->unique())->lockForUpdate()->get()->keyBy('id');
            $back = $recent->filter(fn (GuestOrderLine $l) => ! $l->billed_at
                && (! $l->bill_submission_id || in_array($bills[$l->bill_submission_id]?->status, [SubmissionStatus::Pending, SubmissionStatus::Failed], true)));
            foreach ($back->pluck('bill_submission_id')->filter()->unique() as $id) {
                $rest = GuestOrderLine::where('bill_submission_id', $id)->whereNotIn('id', $back->modelKeys())->exists();
                if (! $rest) {
                    $bills[$id]->forceFill(['status' => SubmissionStatus::Rejected, 'decision_note' => 'Dikembalikan ke layar sebelum masuk tagihan.'])->save();
                }
            }
            GuestOrderLine::whereIn('id', $back->modelKeys())->update(['prepared_at' => null, 'prepared_by' => null, 'bill_submission_id' => null]);

            return $back;
        });
        if ($back->isEmpty()) {
            return back()->with('notice', 'Menu itu sudah masuk tagihan kasir. Hapus dari tagihan di kasir bila perlu.');
        }

        return back()->with('notice', self::summary($back, 'kembali ke antrian'));
    }

    /** The lines asked for that belong to this screen: this station, of the device's outlet. */
    private function lines(Request $request, string $station): Builder
    {
        $ids = $request->validate([
            'line_ids' => ['required', 'array', 'min:1', 'max:50'],
            'line_ids.*' => ['integer'],
        ])['line_ids'];
        $outlet = $request->attributes->get('device')->outlet_id;

        return GuestOrderLine::with('order.table')->whereIn('id', $ids)->where('station', $station)
            ->whereHas('order', fn ($q) => $q->where('outlet_id', $outlet));
    }

    /** "Meja 5: 2× Sirloin Wagyu, 1× Teh keluar." per table. */
    private static function summary(Collection $lines, string $what): string
    {
        return $lines->groupBy(fn (GuestOrderLine $l) => $l->order->table->label())
            ->map(fn ($group, $table) => "{$table}: ".$group->map(fn (GuestOrderLine $l) => "{$l->qty}× {$l->name}")->implode(', ')." {$what}.")
            ->implode(' ');
    }
}
