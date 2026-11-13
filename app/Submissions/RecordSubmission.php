<?php

namespace App\Submissions;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Product;
use App\Models\Submission;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Stores an input from a device and queues it for Odoo. Safe to call again with the
 * same client_ref: the first record is returned and nothing is queued twice.
 */
class RecordSubmission
{
    /** @return array{0: Submission, 1: bool} the submission and whether it was newly created */
    public function handle(array $data): array
    {
        if ($existing = Submission::where('client_ref', $data['client_ref'])->first()) {
            return [$existing, false];
        }

        $type = SubmissionType::from($data['type']);
        $data['payload'] = $this->normalizePayload($type, $data['payload']);
        $status = $this->needsApproval($type, $data['payload']) ? SubmissionStatus::Held : SubmissionStatus::Pending;

        try {
            $submission = Submission::create([...$data, 'type' => $type, 'status' => $status]);
        } catch (UniqueConstraintViolationException) {
            // Two retries raced; the other one won.
            return [Submission::where('client_ref', $data['client_ref'])->firstOrFail(), false];
        }

        if ($status === SubmissionStatus::Pending) {
            PushSubmissionToOdoo::dispatch($submission->id)->afterCommit();
        }

        return [$submission, true];
    }

    /**
     * Rebuilds the payload from server data so values never come from the client.
     * Waste: the product is looked up in the tenant's catalog and priced from its Odoo cost.
     */
    private function normalizePayload(SubmissionType $type, array $payload): array
    {
        if ($type !== SubmissionType::Waste) {
            return $payload;
        }

        $product = Product::where('active', true)->findOrFail($payload['product_id'] ?? null);
        $quantity = round((float) $payload['quantity'], 3);

        return [
            'product_id' => $product->id,
            'odoo_product_id' => $product->odoo_product_id,
            'product_name' => $product->name,
            'uom' => $product->uom,
            'quantity' => $quantity,
            'unit_cost' => (float) $product->unit_cost,
            'estimated_value' => (int) round($quantity * (float) $product->unit_cost),
            'reason' => $payload['reason'] ?? null,
            'note' => $payload['note'] ?? null,
        ];
    }

    private function needsApproval(SubmissionType $type, array $payload): bool
    {
        return match ($type) {
            SubmissionType::Waste => (int) ($payload['estimated_value'] ?? 0) > config('odoo.waste_approval_threshold'),
            SubmissionType::StockCount, SubmissionType::PurchaseRequest => true,
            SubmissionType::Receipt => false,
        };
    }
}
