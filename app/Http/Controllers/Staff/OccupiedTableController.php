<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\ChecksManagerPin;
use App\Models\DiningTable;
use App\Models\TableBill;
use App\Models\TableSession;
use App\Ordering\TableOccupancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Tables in use (App\Ordering\TableOccupancy), from the service station and the cashier's recap: the cashier marks a
 * bill paid, staff move guests to a free table, and the outlet's manager unlocks a table with their PIN. Outlet
 * always from the device.
 */
class OccupiedTableController extends Controller
{
    use ChecksManagerPin;

    public function __construct(private TableOccupancy $occupancy) {}

    public function pay(Request $request, int $bill): RedirectResponse
    {
        $tableBill = TableBill::where('outlet_id', $request->attributes->get('device')->outlet_id)->findOrFail($bill);

        return back()->with('notice', $this->occupancy->pay($tableBill, $request->attributes->get('staff')));
    }

    public function move(Request $request, int $session): RedirectResponse
    {
        $data = $request->validate([
            'table_id' => ['required', 'integer'],
            'bill_ids' => ['nullable', 'array', 'max:20'],
            'bill_ids.*' => ['integer'],
        ], ['table_id.required' => 'Pilih meja tujuan.']);
        $outlet = $request->attributes->get('device')->outlet_id;
        $tableSession = TableSession::where('outlet_id', $outlet)->findOrFail($session);
        $target = DiningTable::where('outlet_id', $outlet)->find($data['table_id'])
            ?? throw ValidationException::withMessages(['table_id' => 'Pilih meja outlet ini.']);

        $notice = $this->occupancy->move($tableSession, $data['bill_ids'] ?? null, $target, $request->attributes->get('staff'));

        return back()->with('notice', $notice);
    }

    public function unlock(Request $request, int $session): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:200'],
            'manager_id' => ['required', 'integer'],
            'pin' => ['required', 'string', 'max:12'],
        ], [
            'reason.required' => 'Tulis alasan membuka meja.',
            'manager_id.required' => 'Pilih manager yang menyetujui.',
            'pin.required' => 'Masukkan PIN manager.',
        ]);
        $device = $request->attributes->get('device');
        $tableSession = TableSession::where('outlet_id', $device->outlet_id)->findOrFail($session);
        $manager = $this->managerByPin($device, (int) $data['manager_id'], $data['pin']);

        return back()->with('notice', $this->occupancy->unlock($tableSession, $request->attributes->get('staff'), $manager, $data['reason']));
    }
}
