<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\ManagesOutlet;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\Outlet;
use App\Models\Submission;
use App\Staff\SubmissionSummary;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Kelola meja" for the outlet's manager: add a table, change its number or seats, or take it out of the floor plan.
 * Odoo's restaurant floor plan stays the record (the cashier bills by its tables): each change is a table_change
 * Submission sent by TableLayoutWriter, after which the menu sync copies the tables back and gives a new one its QR.
 * Changes apply at once, without back office approval.
 */
class TableManageController extends Controller
{
    use ManagesOutlet;

    public const MAX_SEATS = 50;

    public function index(Request $request): Response
    {
        $staff = $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;
        $tables = $this->tables($outlet);

        return Inertia::render('staf/KelolaMeja', [
            'outlet' => $outlet->name,
            'staff' => $staff->name,
            'ready' => $this->floor($outlet) !== null,
            'tables' => $tables->map(fn (DiningTable $t) => ['id' => $t->id, 'number' => $t->number, 'seats' => $t->seats, 'floor' => $t->floor_name])->values(),
            'totals' => ['tables' => $tables->count(), 'seats' => (int) $tables->sum('seats')],
            'nextNumber' => ((int) $tables->max('number')) + 1,
            'maxSeats' => self::MAX_SEATS,
            'changes' => Submission::with('staffMember:id,name')
                ->where('outlet_id', $outlet->id)->where('type', SubmissionType::TableChange)
                ->where(fn ($q) => $q->whereIn('status', [SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Failed])
                    ->orWhere('created_at', '>=', now(config('app.display_timezone'))->startOfDay()->utc()))
                ->latest()->limit(10)->get()
                ->map(fn (Submission $s) => SubmissionSummary::for($s)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $staff = $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;
        $data = $this->validated($request);
        if ($this->sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        $floor = $this->floor($outlet) ?? throw ValidationException::withMessages(['number' => 'Outlet ini belum punya kasir restoran dengan denah meja di Odoo.']);
        $this->numberFree($outlet, $data['number']);

        $this->queue($request, $staff, SubmissionType::TableChange, $data['client_ref'], [
            'action' => 'add',
            'odoo_floor_id' => $floor->odoo_floor_id,
            'floor' => $floor->floor_name,
            'number' => $data['number'],
            'seats' => $data['seats'],
            'summary' => "tambah Meja {$data['number']}, {$data['seats']} kursi",
        ]);

        return back()->with('notice', "Meja {$data['number']} ({$data['seats']} kursi) dikirim ke kasir. Kartu QR-nya muncul setelah tersalin.");
    }

    public function update(Request $request, int $table): RedirectResponse
    {
        $staff = $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;
        $table = $this->find($outlet, $table);
        $data = $this->validated($request);
        if ($this->sentBefore($data['client_ref'])) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        if ($data['number'] === $table->number && $data['seats'] === $table->seats) {
            return back()->with('notice', "{$table->label()} tidak berubah.");
        }
        if ($data['number'] !== $table->number) {
            $this->numberFree($outlet, $data['number'], $table);
        }

        $label = $data['number'] !== $table->number ? "{$table->label()} menjadi Meja {$data['number']}, {$data['seats']} kursi" : "{$table->label()} menjadi {$data['seats']} kursi";
        $this->queue($request, $staff, SubmissionType::TableChange, $data['client_ref'], [
            'action' => 'update',
            'table_id' => $table->id,
            'odoo_table_id' => $table->odoo_table_id,
            'odoo_floor_id' => $table->odoo_floor_id,
            'number' => $data['number'],
            'seats' => $data['seats'],
            'before' => ['number' => $table->number, 'seats' => $table->seats],
            'summary' => $label,
        ]);

        return back()->with('notice', "{$label}. Dikirim ke kasir.");
    }

    /** Out of the floor plan (archived in Odoo): its QR then shows "not found". Not while an order on it is unbilled. */
    public function deactivate(Request $request, int $table): RedirectResponse
    {
        $staff = $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;
        $table = $this->find($outlet, $table);
        $ref = $request->validate(['client_ref' => ['required', 'uuid']])['client_ref'];
        if ($this->sentBefore($ref)) {
            return back()->with('notice', 'Perubahan ini sudah tercatat.');
        }
        if ($this->hasOpenOrder($table)) {
            throw ValidationException::withMessages(['table' => "{$table->label()} masih punya pesanan yang belum masuk tagihan. Selesaikan dulu."]);
        }

        $this->queue($request, $staff, SubmissionType::TableChange, $ref, [
            'action' => 'deactivate',
            'table_id' => $table->id,
            'odoo_table_id' => $table->odoo_table_id,
            'odoo_floor_id' => $table->odoo_floor_id,
            'number' => $table->number,
            'seats' => $table->seats,
            'summary' => "keluarkan {$table->label()} dari denah",
        ]);

        return back()->with('notice', "{$table->label()} dikeluarkan dari denah kasir.");
    }

    /** The QR cards of the outlet's tables, as back office prints them, for the manager's tablet or phone. */
    public function print(Request $request): Response
    {
        $this->manager($request);
        $outlet = $request->attributes->get('device')->outlet;

        return Inertia::render('meja/Cetak', [
            'outlet' => $outlet->only('id', 'name', 'brand'),
            'tables' => $this->tables($outlet)
                ->map(fn (DiningTable $t) => ['id' => $t->id, 'label' => $t->label(), 'floor_name' => $t->floor_name, 'qr_url' => $t->qrUrl()]),
            'back' => ['href' => route('staf.tables.index'), 'label' => 'Kelola meja'],
        ]);
    }

    /** @return array{client_ref: string, number: int, seats: int} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'number' => ['required', 'integer', 'min:1', 'max:999'],
            'seats' => ['required', 'integer', 'min:1', 'max:'.self::MAX_SEATS],
        ], [], ['number' => 'nomor meja', 'seats' => 'jumlah kursi']);

        return ['client_ref' => $data['client_ref'], 'number' => (int) $data['number'], 'seats' => (int) $data['seats']];
    }

    private function tables(Outlet $outlet)
    {
        return DiningTable::where('outlet_id', $outlet->id)->where('active', true)->orderBy('floor_name')->orderBy('number')->get();
    }

    /** A table of the device's outlet: another outlet's, or another tenant's, is not found. */
    private function find(Outlet $outlet, int $id): DiningTable
    {
        return DiningTable::where('outlet_id', $outlet->id)->where('active', true)->findOrFail($id);
    }

    /** The floor new tables go on: the one the outlet's tables already use in its restaurant cashier. */
    private function floor(Outlet $outlet): ?DiningTable
    {
        if (! $outlet->odoo_pos_config_id) {
            return null;
        }

        return DiningTable::where('outlet_id', $outlet->id)->whereNotNull('odoo_floor_id')->orderByDesc('active')->orderBy('id')->first();
    }

    /** Table numbers are what guests, waiters and the cashier call a table: one per number, pending changes included. */
    private function numberFree(Outlet $outlet, int $number, ?DiningTable $except = null): void
    {
        $taken = DiningTable::where('outlet_id', $outlet->id)->where('active', true)->where('number', $number)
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
