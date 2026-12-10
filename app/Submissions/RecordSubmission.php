<?php

namespace App\Submissions;

use App\Jobs\PushSubmissionToOdoo;
use App\Jobs\SnapshotStockCount;
use App\Models\ExpectedReceipt;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Submission;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stores an input from a device and queues it for Odoo. Safe to call again with the
 * same client_ref: the first record is returned and nothing is queued twice.
 */
class RecordSubmission
{
    /** How far ahead staff may ask for goods. */
    public const REQUEST_DAYS_AHEAD = 30;

    /** @return array{0: Submission, 1: bool} the submission and whether it was newly created */
    public function handle(array $data): array
    {
        if ($existing = Submission::where('client_ref', $data['client_ref'])->first()) {
            return [$existing, false];
        }

        $type = SubmissionType::from($data['type']);
        $outlet = Outlet::findOrFail($data['outlet_id'] ?? null);
        $data['recorded_at'] ??= now();
        $data['payload'] = $this->normalizePayload($type, $data['payload'], $outlet);

        // Kept on a device without signal and recorded before a count that is already approved: the count saw the
        // physical stock with this input, so applying it as well would count it twice. Back office decides.
        if (in_array($type, [SubmissionType::Waste, SubmissionType::Receipt], true)
            && ($count = $this->approvedCountAfter($outlet->id, $data['recorded_at']))) {
            $data['payload']['before_count'] = StockCountBaseline::describe($count);
        }

        $status = isset($data['payload']['before_count']) || $this->needsApproval($type, $data['payload'])
            ? SubmissionStatus::Held
            : SubmissionStatus::Pending;

        try {
            $submission = DB::transaction(function () use ($data, $type, $status) {
                $submission = Submission::create([...$data, 'type' => $type, 'status' => $status]);

                if ($type === SubmissionType::Receipt) {
                    $this->claimReceipt($submission);
                }

                return $submission;
            });
        } catch (UniqueConstraintViolationException) {
            // Two retries raced; the other one won.
            return [Submission::where('client_ref', $data['client_ref'])->firstOrFail(), false];
        }

        if ($status === SubmissionStatus::Pending) {
            PushSubmissionToOdoo::dispatch($submission->id)->afterCommit();
        }

        // A count is held for back office; first read what Odoo had at count time so they see the differences.
        if ($type === SubmissionType::StockCount) {
            SnapshotStockCount::dispatch($submission->id)->afterCommit();
        }

        return [$submission, true];
    }

    /**
     * Rebuilds the payload from server data so values never come from the client.
     * Waste: the product is looked up in the tenant's catalog and priced from its Odoo cost; above the photo
     * threshold it needs the photo the controller stored (photo_path).
     * Receipt: products and ordered quantities come from the copy of the Odoo receipt; only the
     * received quantity per line comes from the device.
     * Stock count: products and costs come from the catalog; only the counted quantity comes from the device.
     * Purchase request: products and the estimate come from the catalog; the device sends quantities and a date.
     */
    private function normalizePayload(SubmissionType $type, array $payload, Outlet $outlet): array
    {
        return match ($type) {
            SubmissionType::Waste => $this->normalizeWaste($payload, $outlet),
            SubmissionType::Receipt => $this->normalizeReceipt($payload, $outlet),
            SubmissionType::StockCount => $this->normalizeStockCount($payload, $outlet),
            SubmissionType::PurchaseRequest => $this->normalizePurchaseRequest($payload, $outlet),
            // Made by the kitchen and bar screens (KitchenDisplayController), never sent from a device form.
            SubmissionType::TableBill, SubmissionType::TableBillVoid, SubmissionType::TableMove, SubmissionType::TableChange, SubmissionType::MenuChange, SubmissionType::OptionChange => throw ValidationException::withMessages(['type' => 'Jenis input tidak dikenal.']),
        };
    }

    /** Active products the outlet's Odoo company may use; costs are the outlet's own (Product::costFor). */
    private function catalog(Outlet $outlet): Builder
    {
        return Product::where('active', true)->availableTo($outlet);
    }

    private function normalizeWaste(array $payload, Outlet $outlet): array
    {
        $product = $this->catalog($outlet)->findOrFail($payload['product_id'] ?? null);
        $quantity = round((float) $payload['quantity'], 3);
        $cost = $product->costFor($outlet);
        $value = (int) round($quantity * $cost);

        // Judged on the server's value, so a device cannot skip the photo by sending a lower estimate.
        $threshold = config('odoo.waste_photo_threshold');
        $photo = $this->photoPath($payload, $outlet);
        if ($value > $threshold && ! $photo) {
            throw ValidationException::withMessages([
                'photo' => 'Waste di atas Rp '.number_format($threshold, 0, ',', '.').' wajib difoto. Foto bahannya sebelum dibuang.',
            ]);
        }

        return [
            'product_id' => $product->id,
            'odoo_product_id' => $product->odoo_product_id,
            'product_name' => $product->name,
            'uom' => $product->uom,
            'quantity' => $quantity,
            'unit_cost' => $cost,
            'estimated_value' => $value,
            'reason' => $payload['reason'] ?? null,
            'note' => $payload['note'] ?? null,
            'photo_path' => $photo,
        ];
    }

    /**
     * The photo a staff controller stored for this input. Only a file in the outlet's own tenant folder is taken:
     * the writer sends it to Odoo and back office opens it, so a path from elsewhere must never get in.
     */
    private function photoPath(array $payload, Outlet $outlet): ?string
    {
        $path = $payload['photo_path'] ?? null;
        if ($path === null) {
            return null;
        }
        if (! is_string($path) || ! str_starts_with($path, "tenants/{$outlet->tenant_id}/") || str_contains($path, '..')) {
            throw ValidationException::withMessages(['photo' => 'Foto tidak valid. Foto ulang lalu simpan lagi.']);
        }

        return $path;
    }

    private function normalizeReceipt(array $payload, Outlet $outlet): array
    {
        $receipt = ExpectedReceipt::where('outlet_id', $outlet->id)->findOrFail($payload['expected_receipt_id'] ?? null);

        if ($receipt->submission_id) {
            throw ValidationException::withMessages(['receipt' => 'Kiriman ini sudah dicatat oleh orang lain.']);
        }

        $received = [];
        foreach ($payload['lines'] ?? [] as $line) {
            $received[(int) ($line['move_id'] ?? 0)] = $line['received'] ?? null;
        }

        $lines = [];
        foreach ($receipt->lines as $line) {
            $got = $received[$line['move_id']] ?? null;
            if (! is_numeric($got) || $got < 0) {
                throw ValidationException::withMessages(['lines' => "Isi jumlah yang diterima untuk {$line['product']}."]);
            }
            $got = Quantity::clean($got);
            $lines[] = [...$line, 'received' => $got, 'difference' => Quantity::clean($got - $line['ordered'])];
        }

        if (! array_filter($lines, fn ($l) => $l['received'] > 0)) {
            throw ValidationException::withMessages(['lines' => 'Belum ada barang yang diterima. Bila kiriman tidak datang, hubungi purchasing.']);
        }

        return [
            'expected_receipt_id' => $receipt->id,
            'odoo_picking_id' => $receipt->odoo_picking_id,
            'picking_name' => $receipt->name,
            'origin' => $receipt->origin,
            'supplier' => $receipt->supplier,
            'lines' => $lines,
            'differences' => count(array_filter($lines, fn ($l) => $l['difference'] != 0)),
            'photo_path' => $this->photoPath($payload, $outlet),
            'note' => $payload['note'] ?? null,
        ];
    }

    private function normalizeStockCount(array $payload, Outlet $outlet): array
    {
        $counted = [];
        foreach ($payload['lines'] ?? [] as $line) {
            $id = (int) ($line['product_id'] ?? 0);
            if (isset($counted[$id])) {
                throw ValidationException::withMessages(['lines' => 'Setiap barang cukup dihitung sekali.']);
            }
            if (! is_numeric($line['counted'] ?? null) || $line['counted'] < 0) {
                throw ValidationException::withMessages(['lines' => 'Jumlah hitung tidak valid.']);
            }
            $counted[$id] = Quantity::clean($line['counted']);
        }

        if (! $counted) {
            throw ValidationException::withMessages(['lines' => 'Belum ada barang yang dihitung.']);
        }

        $products = $this->catalog($outlet)->whereIn('id', array_keys($counted))->get()->keyBy('id');
        if ($products->count() !== count($counted)) {
            throw ValidationException::withMessages(['lines' => 'Ada barang yang tidak ditemukan.']);
        }

        return [
            'lines' => array_map(fn (int $id) => [
                'product_id' => $id,
                'odoo_product_id' => $products[$id]->odoo_product_id,
                'product_name' => $products[$id]->name,
                'uom' => $products[$id]->uom,
                'unit_cost' => $products[$id]->costFor($outlet),
                'counted' => $counted[$id],
            ], array_keys($counted)),
            'note' => $payload['note'] ?? null,
        ];
    }

    private function normalizePurchaseRequest(array $payload, Outlet $outlet): array
    {
        $wanted = [];
        foreach ($payload['lines'] ?? [] as $line) {
            $id = (int) ($line['product_id'] ?? 0);
            if (isset($wanted[$id])) {
                throw ValidationException::withMessages(['lines' => 'Setiap barang cukup diminta sekali.']);
            }
            if (! is_numeric($line['quantity'] ?? null) || $line['quantity'] <= 0) {
                throw ValidationException::withMessages(['lines' => 'Jumlah yang diminta harus lebih dari 0.']);
            }
            $wanted[$id] = Quantity::clean($line['quantity']);
        }

        if (! $wanted) {
            throw ValidationException::withMessages(['lines' => 'Belum ada barang yang diminta.']);
        }

        $products = $this->catalog($outlet)->where('purchasable', true)->whereIn('id', array_keys($wanted))->get()->keyBy('id');
        if ($products->count() !== count($wanted)) {
            throw ValidationException::withMessages(['lines' => 'Ada barang yang tidak ditemukan.']);
        }

        $lines = array_map(function (int $id) use ($products, $wanted, $outlet) {
            $cost = $products[$id]->costFor($outlet);

            return [
                'product_id' => $id,
                'odoo_product_id' => $products[$id]->odoo_product_id,
                'product_name' => $products[$id]->name,
                'uom' => $products[$id]->uom,
                'quantity' => $wanted[$id],
                'unit_cost' => $cost,
                'estimated_value' => (int) round($wanted[$id] * $cost),
            ];
        }, array_keys($wanted));

        return [
            'lines' => $lines,
            // An estimate from the last known cost; the supplier's price is set on the RFQ in Odoo.
            'estimated_value' => array_sum(array_column($lines, 'estimated_value')),
            'needed_by' => $this->neededBy($payload['needed_by'] ?? null),
            'note' => $payload['note'] ?? null,
        ];
    }

    /** A date at the outlet (display timezone) from today up to a month ahead. */
    private function neededBy(mixed $value): string
    {
        $tz = config('app.display_timezone');
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? Carbon::createFromFormat('!Y-m-d', $value, $tz) : null;
        $today = now($tz)->startOfDay();

        if (! $date || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages(['needed_by' => 'Pilih tanggal barang dibutuhkan.']);
        }
        if ($date->lt($today) || $date->gt($today->copy()->addDays(self::REQUEST_DAYS_AHEAD))) {
            throw ValidationException::withMessages(['needed_by' => 'Pilih tanggal mulai hari ini sampai '.self::REQUEST_DAYS_AHEAD.' hari ke depan.']);
        }

        return $value;
    }

    /** The latest stock count of the outlet, approved (or already in Odoo), that was recorded after $recordedAt. */
    private function approvedCountAfter(int $outletId, Carbon $recordedAt): ?Submission
    {
        return Submission::where('outlet_id', $outletId)
            ->where('type', SubmissionType::StockCount)
            ->whereIn('status', [SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Sent, SubmissionStatus::Failed])
            ->where('recorded_at', '>', $recordedAt)
            ->latest('recorded_at')
            ->first();
    }

    /** Marks the delivery as recorded in the same transaction; a second device racing for it loses. */
    private function claimReceipt(Submission $submission): void
    {
        $claimed = ExpectedReceipt::whereKey($submission->payload['expected_receipt_id'])
            ->whereNull('submission_id')
            ->update(['submission_id' => $submission->id]);

        if (! $claimed) {
            throw ValidationException::withMessages(['receipt' => 'Kiriman ini sudah dicatat oleh orang lain.']);
        }
    }

    private function needsApproval(SubmissionType $type, array $payload): bool
    {
        return match ($type) {
            SubmissionType::Waste => (int) ($payload['estimated_value'] ?? 0) > config('odoo.waste_approval_threshold'),
            SubmissionType::StockCount, SubmissionType::PurchaseRequest => true,
            SubmissionType::Receipt, SubmissionType::TableBill, SubmissionType::TableBillVoid, SubmissionType::TableMove, SubmissionType::TableChange, SubmissionType::MenuChange, SubmissionType::OptionChange => false,
        };
    }
}
