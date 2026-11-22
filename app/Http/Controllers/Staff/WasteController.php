<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\AnswersSave;
use App\Models\Product;
use App\Staff\SubmissionSummary;
use App\Submissions\RecordSubmission;
use App\Submissions\SubmissionStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WasteController extends Controller
{
    use AnswersSave;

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
            // The screen asks for a photo above this; the server checks again on its own value.
            'photoThreshold' => config('odoo.waste_photo_threshold'),
            'photoMaxKb' => config('staff.photo_max_kb'),
        ]);
    }

    public function store(Request $request, RecordSubmission $record): JsonResponse|RedirectResponse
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
            // Required above config('odoo.waste_photo_threshold'), which RecordSubmission checks on the server's value.
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('staff.photo_max_kb')],
        ], [], ['product_id' => 'bahan', 'quantity' => 'jumlah', 'reason' => 'alasan', 'photo' => 'foto']);

        $recordedAt = $this->recordedAt($request);

        // Named after the client_ref, so a retried upload replaces the same file instead of adding one.
        $path = null;
        if ($file = $request->file('photo')) {
            $path = $file->storeAs(
                "tenants/{$device->tenant_id}/waste",
                hash('sha256', $data['client_ref']).'.'.$file->extension(),
                config('staff.photo_disk'),
            );
        }

        try {
            [$submission, $created] = $record->handle([
                'client_ref' => $data['client_ref'],
                'type' => 'waste',
                'recorded_at' => $recordedAt,
                'outlet_id' => $device->outlet_id,
                'staff_member_id' => $staff->id,
                'payload' => [
                    'product_id' => $data['product_id'],
                    'quantity' => $data['quantity'],
                    'reason' => $data['reason'],
                    'note' => $data['note'] ?? null,
                    'photo_path' => $path,
                ],
            ]);
        } catch (ValidationException $e) {
            // Only a new client_ref can fail here, so the file belongs to nobody yet.
            if ($path) {
                Storage::disk(config('staff.photo_disk'))->delete($path);
            }
            throw $e;
        }

        $p = $submission->payload;
        $notice = "Waste {$p['product_name']} ".SubmissionSummary::qty($p['quantity'])." {$p['uom']} tercatat.";
        if (isset($p['before_count'])) {
            $notice .= ' Dicatat sebelum hitung stok yang sudah disetujui, jadi diperiksa back office dulu.';
        } elseif ($submission->status === SubmissionStatus::Held) {
            $notice .= ' Nilainya di atas batas, jadi menunggu persetujuan back office.';
        }

        return $this->saved($request, $submission, $created, $notice);
    }
}
