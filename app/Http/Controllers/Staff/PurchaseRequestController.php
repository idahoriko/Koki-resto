<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Submissions\RecordSubmission;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Minta barang: staff ask purchasing for goods; purchasing picks the supplier when approving. */
class PurchaseRequestController extends Controller
{
    public function create(Request $request): Response
    {
        $device = $request->attributes->get('device');
        // Dates at the outlet, from the server's clock, so a tablet with a wrong clock still offers the right days.
        $today = now(config('app.display_timezone'))->startOfDay();

        return Inertia::render('staf/PurchaseRequest', [
            'device' => ['name' => $device->name, 'kind' => $device->kind, 'outlet' => $device->outlet->name],
            'staff' => ['name' => $request->attributes->get('staff')->name],
            'products' => Product::where('active', true)->where('purchasable', true)->availableTo($device->outlet)->orderBy('category')->orderBy('name')
                ->get(['id', 'name', 'uom', 'category']),
            'dates' => [
                'today' => $today->toDateString(),
                'tomorrow' => $today->copy()->addDay()->toDateString(),
                'max' => $today->copy()->addDays(RecordSubmission::REQUEST_DAYS_AHEAD)->toDateString(),
            ],
        ]);
    }

    public function store(Request $request, RecordSubmission $record): RedirectResponse
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');

        $data = $request->validate([
            'client_ref' => ['required', 'string', 'max:64'],
            'lines' => ['required', 'array', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', function ($attr, $value, $fail) use ($device) {
                if (! Product::whereKey($value)->where('active', true)->where('purchasable', true)->availableTo($device->outlet)->exists()) {
                    $fail('Barang tidak ditemukan.');
                }
            }],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            // The range (today up to a month ahead, outlet time) is checked by RecordSubmission.
            'needed_by' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'lines.required' => 'Belum ada barang yang diminta.',
            'lines.*.product_id.distinct' => 'Setiap barang cukup diminta sekali.',
            'needed_by.*' => 'Pilih tanggal barang dibutuhkan.',
        ], ['lines.*.quantity' => 'jumlah']);

        [$submission] = $record->handle([
            'client_ref' => $data['client_ref'],
            'type' => 'purchase_request',
            'outlet_id' => $device->outlet_id,
            'staff_member_id' => $staff->id,
            'payload' => ['lines' => $data['lines'], 'needed_by' => $data['needed_by'], 'note' => $data['note'] ?? null],
        ]);

        $notice = 'Permintaan '.count($submission->payload['lines']).' barang terkirim ke purchasing untuk diperiksa.';
        $flash = ['notice' => $notice, 'saved' => $data['client_ref']];

        if ($device->isTablet()) {
            $request->session()->forget('staff');

            return redirect()->route('staf.login')->with($flash);
        }

        return redirect()->route('staf.home')->with($flash);
    }
}
