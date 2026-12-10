<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\ManagesOutlet;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Ordering\TableEditor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Kelola meja" for the outlet's manager, with the rules of TableEditor: add a table, change its number or seats, or
 * take it out of the floor plan. Changes go to the Odoo cashier at once, without back office approval.
 */
class TableManageController extends Controller
{
    use ManagesOutlet;

    public function __construct(private TableEditor $editor) {}

    public function index(Request $request): Response
    {
        $staff = $this->manager($request);
        $outlet = $this->outlet($request);
        $tables = $this->editor->tables($outlet);

        return Inertia::render('staf/KelolaMeja', [
            'outlet' => $outlet->name,
            'staff' => $staff->name,
            'ready' => $this->editor->floor($outlet) !== null,
            'tables' => $tables->map(fn (DiningTable $t) => ['id' => $t->id, 'number' => $t->number, 'seats' => $t->seats, 'floor' => $t->floor_name])->values(),
            'totals' => TableEditor::totals($tables),
            'nextNumber' => ((int) $tables->max('number')) + 1,
            'maxSeats' => TableEditor::MAX_SEATS,
            'changes' => $this->editor->recentChanges($outlet),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $by = $this->changedBy($request);

        return back()->with('notice', $this->editor->add($this->outlet($request), $this->editor->validated($request), $by));
    }

    public function update(Request $request, int $table): RedirectResponse
    {
        $by = $this->changedBy($request);
        $table = $this->find($this->outlet($request), $table);

        return back()->with('notice', $this->editor->update($table, $this->editor->validated($request), $by));
    }

    public function deactivate(Request $request, int $table): RedirectResponse
    {
        $by = $this->changedBy($request);
        $table = $this->find($this->outlet($request), $table);
        $ref = $request->validate(['client_ref' => ['required', 'uuid']])['client_ref'];

        return back()->with('notice', $this->editor->deactivate($table, $ref, $by));
    }

    /** The QR cards of the outlet's tables, as back office prints them, for the manager's tablet or phone. */
    public function print(Request $request): Response
    {
        $this->manager($request);
        $outlet = $this->outlet($request);

        return Inertia::render('meja/Cetak', [
            'outlet' => $outlet->only('id', 'name', 'brand'),
            'tables' => $this->editor->tables($outlet)
                ->map(fn (DiningTable $t) => ['id' => $t->id, 'label' => $t->label(), 'floor_name' => $t->floor_name, 'qr_url' => $t->qrUrl()]),
            'back' => ['href' => route('staf.tables.index'), 'label' => 'Kelola meja'],
        ]);
    }

    /** A table in use at the device's outlet: another outlet's, or another tenant's, is not found. */
    private function find(Outlet $outlet, int $id): DiningTable
    {
        return DiningTable::seated()->where('outlet_id', $outlet->id)->where('active', true)->findOrFail($id);
    }
}
