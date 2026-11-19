<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Staff\SubmissionSummary;
use App\Submissions\RecordSubmission;
use App\Submissions\SubmissionStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WasteController extends Controller
{
    public function create(Request $request): Response
    {
        $device = $request->attributes->get('device');

        return Inertia::render('staf/Waste', [
            'device' => ['name' => $device->name, 'kind' => $device->kind, 'outlet' => $device->outlet->name],
            'staff' => ['name' => $request->attributes->get('staff')->name],
            // unit_cost (this outlet's) is for the on-screen estimate only; the server prices the waste again on save.
            'products' => Product::where('active', true)->availableTo($device->outlet)->orderBy('name')->get()
                ->map(fn (Product $p) => [
                    'id' => $p->id, 'name' => $p->name, 'uom' => $p->uom, 'category' => $p->category,
                    'unit_cost' => $p->costFor($device->outlet),
                ]),
            'reasons' => config('staff.waste_reasons'),
            'approvalThreshold' => config('odoo.waste_approval_threshold'),
        ]);
    }

    public function store(Request $request, RecordSubmission $record): RedirectResponse
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');

        $data = $request->validate([
            'client_ref' => ['required', 'string', 'max:64'],
            'product_id' => ['required', 'integer', function ($attr, $value, $fail) use ($device) {
                if (! Product::whereKey($value)->where('active', true)->availableTo($device->outlet)->exists()) {
                    $fail('Bahan tidak ditemukan.');
                }
            }],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:10000'],
            'reason' => ['required', Rule::in(config('staff.waste_reasons'))],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], ['product_id' => 'bahan', 'quantity' => 'jumlah', 'reason' => 'alasan']);

        [$submission] = $record->handle([
            'client_ref' => $data['client_ref'],
            'type' => 'waste',
            'outlet_id' => $device->outlet_id,
            'staff_member_id' => $staff->id,
            'payload' => [
                'product_id' => $data['product_id'],
                'quantity' => $data['quantity'],
                'reason' => $data['reason'],
                'note' => $data['note'] ?? null,
            ],
        ]);

        $p = $submission->payload;
        $notice = "Waste {$p['product_name']} ".SubmissionSummary::qty($p['quantity'])." {$p['uom']} tercatat.";
        if ($submission->status === SubmissionStatus::Held) {
            $notice .= ' Nilainya di atas batas, jadi menunggu persetujuan back office.';
        }

        // A shared tablet locks after every input so the next person enters their own PIN.
        if ($device->isTablet()) {
            $request->session()->forget('staff');

            return redirect()->route('staf.login')->with('notice', $notice);
        }

        return redirect()->route('staf.home')->with('notice', $notice);
    }
}
