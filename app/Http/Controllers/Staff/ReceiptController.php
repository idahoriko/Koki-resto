<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\Concerns\AnswersSave;
use App\Models\ExpectedReceipt;
use App\Odoo\Sync\SyncExpectedReceipts;
use App\Submissions\RecordSubmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReceiptController extends Controller
{
    use AnswersSave;

    public function index(Request $request): Response
    {
        $device = $request->attributes->get('device');
        $tz = config('app.display_timezone');
        $receipts = ExpectedReceipt::openFor($device->outlet_id)->orderBy('scheduled_at')->orderBy('id')->get();

        return Inertia::render('staf/Receipts', [
            ...$this->frame($request),
            'receipts' => $receipts->map(fn (ExpectedReceipt $r) => [
                'id' => $r->id,
                'supplier' => $r->supplier ?? 'Supplier',
                'origin' => $r->origin ?? $r->name,
                'items' => count($r->lines),
                'expected' => $r->scheduled_at?->timezone($tz)->translatedFormat('j M, H.i'),
            ]),
            'syncedAt' => SyncExpectedReceipts::lastSyncedAt($device->outlet_id)?->timezone($tz)->format('H.i'),
        ]);
    }

    public function show(Request $request, int $receipt): Response|RedirectResponse
    {
        $device = $request->attributes->get('device');
        $r = ExpectedReceipt::openFor($device->outlet_id)->find($receipt);

        if (! $r) {
            return redirect()->route('staf.receipts.index')->with('notice', 'Kiriman ini sudah dicatat atau sudah tidak ada di daftar.');
        }

        return Inertia::render('staf/Receipt', [
            ...$this->frame($request),
            'receipt' => [
                'id' => $r->id,
                'supplier' => $r->supplier ?? 'Supplier',
                'origin' => $r->origin ?? $r->name,
                // Ordered quantities are shown: staff check the delivery against the order and correct what differs.
                'lines' => array_map(fn ($l) => [
                    'move_id' => $l['move_id'], 'product' => $l['product'], 'uom' => $l['uom'], 'ordered' => $l['ordered'],
                ], $r->lines),
            ],
            'photoMaxKb' => config('staff.photo_max_kb'),
        ]);
    }

    public function store(Request $request, int $receipt, RecordSubmission $record): JsonResponse|RedirectResponse
    {
        $device = $request->attributes->get('device');
        $staff = $request->attributes->get('staff');
        // Scoped to the device's outlet. Already-recorded deliveries are still found here, so a retry
        // with the same client_ref returns the first save instead of an error.
        $r = ExpectedReceipt::where('outlet_id', $device->outlet_id)->findOrFail($receipt);

        $data = $request->validate([
            'client_ref' => ['required', 'string', 'max:64'],
            'lines' => ['required', 'array', 'max:200'],
            'lines.*.move_id' => ['required', 'integer'],
            'lines.*.received' => ['required', 'numeric', 'min:0', 'max:100000'],
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('staff.photo_max_kb')],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'photo.required' => 'Foto surat jalan atau nota wajib dilampirkan.',
        ], ['photo' => 'foto surat jalan', 'lines.*.received' => 'jumlah diterima']);

        $recordedAt = $this->recordedAt($request);

        // Named after the client_ref, so a retried upload replaces the same file instead of adding one.
        $file = $request->file('photo');
        $path = $file->storeAs(
            "tenants/{$device->tenant_id}/receipts",
            hash('sha256', $data['client_ref']).'.'.$file->extension(),
            config('staff.photo_disk'),
        );

        try {
            [$submission, $created] = $record->handle([
                'client_ref' => $data['client_ref'],
                'type' => 'receipt',
                'recorded_at' => $recordedAt,
                'outlet_id' => $device->outlet_id,
                'staff_member_id' => $staff->id,
                'payload' => [
                    'expected_receipt_id' => $r->id,
                    'lines' => $data['lines'],
                    'photo_path' => $path,
                    'note' => $data['note'] ?? null,
                ],
            ]);
        } catch (ValidationException $e) {
            // Only a new client_ref can fail here, so the file belongs to nobody yet.
            Storage::disk(config('staff.photo_disk'))->delete($path);
            throw $e;
        }

        $p = $submission->payload;
        $notice = 'Penerimaan '.($p['origin'] ?? $p['picking_name']).' tersimpan.';
        if ($p['differences']) {
            $notice .= " {$p['differences']} barang berbeda dari pesanan; selisihnya dicatat untuk purchasing.";
        }
        if (array_filter($p['lines'], fn ($l) => $l['received'] < $l['ordered'])) {
            $notice .= ' Kekurangannya menjadi kiriman susulan.';
        }
        if (isset($p['before_count'])) {
            $notice .= ' Dicatat sebelum hitung stok yang sudah disetujui, jadi diperiksa back office dulu.';
        }

        return $this->saved($request, $submission, $created, $notice);
    }

    private function frame(Request $request): array
    {
        $device = $request->attributes->get('device');

        return [
            'device' => ['name' => $device->name, 'kind' => $device->kind, 'outlet' => $device->outlet->name],
            'staff' => ['name' => $request->attributes->get('staff')->name],
        ];
    }
}
