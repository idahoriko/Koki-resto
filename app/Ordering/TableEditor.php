<?php

namespace App\Ordering;

use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\Outlet;
use App\Models\Submission;
use App\Staff\SubmissionSummary;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keeping an outlet's tables, for its manager (Staff\TableManageController) and back office (DiningTableController):
 * add a table, change its number or seats, or take it out of the floor plan. Odoo's restaurant floor plan stays the
 * record (the cashier bills by its tables): each change is a table_change Submission sent by TableLayoutWriter at once,
 * after which the menu sync copies the tables back and gives a new one its QR.
 */
class TableEditor
{
    public const MAX_SEATS = 50;

    /** @return array{client_ref: string, number: int, seats: int} */
    public function validated(Request $request): array
    {
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'number' => ['required', 'integer', 'min:1', 'max:999'],
            'seats' => ['required', 'integer', 'min:1', 'max:'.self::MAX_SEATS],
        ], [], ['number' => 'nomor meja', 'seats' => 'jumlah kursi']);

        return ['client_ref' => $data['client_ref'], 'number' => (int) $data['number'], 'seats' => (int) $data['seats']];
    }

    public function add(Outlet $outlet, array $data, ChangedBy $by): string
    {
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return 'Perubahan ini sudah tercatat.';
        }
        $floor = $this->floor($outlet) ?? throw ValidationException::withMessages(['number' => 'Outlet ini belum punya kasir restoran dengan denah meja di Odoo.']);
        $this->numberFree($outlet, $data['number']);

        $by->record($outlet, SubmissionType::TableChange, $data['client_ref'], [
            'action' => 'add',
            'odoo_floor_id' => $floor->odoo_floor_id,
            'floor' => $floor->floor_name,
            'number' => $data['number'],
            'seats' => $data['seats'],
            'summary' => "tambah Meja {$data['number']}, {$data['seats']} kursi",
        ]);

        return "Meja {$data['number']} ({$data['seats']} kursi) dikirim ke kasir. Kartu QR-nya muncul setelah tersalin.";
    }

    public function update(DiningTable $table, array $data, ChangedBy $by): string
    {
        if (ChangedBy::sentBefore($data['client_ref'])) {
            return 'Perubahan ini sudah tercatat.';
        }
        if ($data['number'] === $table->number && $data['seats'] === $table->seats) {
            return "{$table->label()} tidak berubah.";
        }
        if ($data['number'] !== $table->number) {
            $this->numberFree($table->outlet, $data['number'], $table);
        }

        $label = $data['number'] !== $table->number ? "{$table->label()} menjadi Meja {$data['number']}, {$data['seats']} kursi" : "{$table->label()} menjadi {$data['seats']} kursi";
        $by->record($table->outlet, SubmissionType::TableChange, $data['client_ref'], [
            'action' => 'update',
            'table_id' => $table->id,
            'odoo_table_id' => $table->odoo_table_id,
            'odoo_floor_id' => $table->odoo_floor_id,
            'number' => $data['number'],
            'seats' => $data['seats'],
            'before' => ['number' => $table->number, 'seats' => $table->seats],
            'summary' => $label,
        ]);

        return "{$label}. Dikirim ke kasir.";
    }

    /** Out of the floor plan (archived in Odoo): its QR then shows "not found". Not while an order on it is unbilled. */
    public function deactivate(DiningTable $table, string $clientRef, ChangedBy $by): string
    {
        if (ChangedBy::sentBefore($clientRef)) {
            return 'Perubahan ini sudah tercatat.';
        }
        if ($this->hasOpenOrder($table)) {
            throw ValidationException::withMessages(['table' => "{$table->label()} masih punya pesanan yang belum masuk tagihan. Selesaikan dulu."]);
        }

        $by->record($table->outlet, SubmissionType::TableChange, $clientRef, [
            'action' => 'deactivate',
            'table_id' => $table->id,
            'odoo_table_id' => $table->odoo_table_id,
            'odoo_floor_id' => $table->odoo_floor_id,
            'number' => $table->number,
            'seats' => $table->seats,
            'summary' => "keluarkan {$table->label()} dari denah",
        ]);

        return "{$table->label()} dikeluarkan dari denah kasir.";
    }

    /** @return Collection<int, DiningTable> the outlet's tables in use */
    public function tables(Outlet $outlet): Collection
    {
        return DiningTable::seated()->where('outlet_id', $outlet->id)->where('active', true)->orderBy('floor_name')->orderBy('number')->get();
    }

    /** @return array{tables: int, seats: int} */
    public static function totals(Collection $tables): array
    {
        return ['tables' => $tables->count(), 'seats' => (int) $tables->sum('seats')];
    }

    /** The floor new tables go on: the one the outlet's tables already use in its restaurant cashier. */
    public function floor(Outlet $outlet): ?DiningTable
    {
        if (! $outlet->odoo_pos_config_id) {
            return null;
        }

        return DiningTable::where('outlet_id', $outlet->id)->whereNotNull('odoo_floor_id')->orderByDesc('active')->orderBy('id')->first();
    }

    /** The outlet's table changes on their way to the cashier, those that failed, and today's. */
    public function recentChanges(Outlet $outlet): Collection
    {
        return Submission::with(['staffMember:id,name', 'user:id,name'])
            ->where('outlet_id', $outlet->id)->where('type', SubmissionType::TableChange)
            ->where(fn ($q) => $q->whereIn('status', [SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Failed])
                ->orWhere('created_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc()))
            ->latest()->limit(10)->get()
            ->map(fn (Submission $s) => SubmissionSummary::for($s));
    }

    /** Table numbers are what guests, waiters and the cashier call a table: one per number, pending changes included. */
    private function numberFree(Outlet $outlet, int $number, ?DiningTable $except = null): void
    {
        $taken = DiningTable::seated()->where('outlet_id', $outlet->id)->where('active', true)->where('number', $number)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists();
        $pending = Submission::where('outlet_id', $outlet->id)->where('type', SubmissionType::TableChange)
            ->whereIn('status', [SubmissionStatus::Pending, SubmissionStatus::Sending])->get()
            ->contains(fn (Submission $s) => ($s->payload['action'] ?? null) !== 'deactivate' && (int) ($s->payload['number'] ?? 0) === $number);
        if ($taken || $pending) {
            throw ValidationException::withMessages(['number' => "Meja {$number} sudah ada. Pakai nomor lain."]);
        }
    }

    /** An order on the table that is waiting, or confirmed with a dish neither cancelled nor on the bill yet. */
    private function hasOpenOrder(DiningTable $table): bool
    {
        return GuestOrder::where('dining_table_id', $table->id)
            ->where(fn ($q) => $q->where('status', GuestOrder::WAITING)
                ->orWhere(fn ($q) => $q->where('status', GuestOrder::CONFIRMED)
                    ->whereHas('lines', fn ($l) => $l->whereNull('billed_at')->whereNull('cancelled_at')->where('qty', '>', 0))))
            ->exists();
    }
}
