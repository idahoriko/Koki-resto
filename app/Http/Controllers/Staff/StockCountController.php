<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Submissions\RecordSubmission;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Blind stock count: staff never see Odoo's stock or costs; back office sees the differences when approving. */
class StockCountController extends Controller
{
    public function create(Request $request): Response
    {
        $device = $request->attributes->get('device');

        return Inertia::render('staf/StockCount', [
            'device' => ['name' => $device->name, 'kind' => $device->kind, 'outlet' => $device->outlet->name],
            'staff' => ['name' => $request->attributes->get('staff')->name],
            'products' => Product::where('active', true)->availableTo($device->outlet)->orderBy('category')->orderBy('name')
                ->get(['id', 'name', 'uom', 'category']),
        ]);
    }

    public function store(Request $request, RecordSubmission $record): RedirectResponse
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');

        $data = $request->validate([
            'client_ref' => ['required', 'string', 'max:64'],
            'lines' => ['required', 'array', 'max:1000'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', function ($attr, $value, $fail) use ($device) {
                if (! Product::whereKey($value)->where('active', true)->availableTo($device->outlet)->exists()) {
                    $fail('Barang tidak ditemukan.');
                }
            }],
            'lines.*.counted' => ['required', 'numeric', 'min:0', 'max:100000'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'lines.required' => 'Belum ada barang yang dihitung.',
            'lines.*.product_id.distinct' => 'Setiap barang cukup dihitung sekali.',
        ], ['lines.*.counted' => 'jumlah hitung']);

        [$submission] = $record->handle([
            'client_ref' => $data['client_ref'],
            'type' => 'stock_count',
            'outlet_id' => $device->outlet_id,
            'staff_member_id' => $staff->id,
            'payload' => ['lines' => $data['lines'], 'note' => $data['note'] ?? null],
        ]);

        $notice = 'Hasil hitung '.count($submission->payload['lines']).' barang terkirim ke back office untuk diperiksa.';

        if ($device->isTablet()) {
            $request->session()->forget('staff');

            return redirect()->route('staf.login')->with(['notice' => $notice, 'saved' => $data['client_ref']]);
        }

        return redirect()->route('staf.home')->with(['notice' => $notice, 'saved' => $data['client_ref']]);
    }
}
