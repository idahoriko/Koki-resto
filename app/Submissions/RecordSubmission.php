<?php

namespace App\Submissions;

use App\Jobs\PushSubmissionToOdoo;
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

    private function needsApproval(SubmissionType $type, array $payload): bool
    {
        return match ($type) {
            SubmissionType::Waste => (int) ($payload['estimated_value'] ?? 0) > config('odoo.waste_approval_threshold'),
            SubmissionType::StockCount, SubmissionType::PurchaseRequest => true,
            SubmissionType::Receipt => false,
        };
    }
}
