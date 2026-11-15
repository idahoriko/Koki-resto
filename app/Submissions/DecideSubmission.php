<?php

namespace App\Submissions;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Back office decision on a held input: approve (queue for Odoo) or reject (never sent).
 * The row is locked and re-checked so two people clicking at once cannot both decide it.
 */
class DecideSubmission
{
    public function approve(Submission $submission, User $by, array $payloadChanges = []): Submission
    {
        return DB::transaction(function () use ($submission, $by, $payloadChanges) {
            $fresh = $this->lockHeld($submission);

            // The count is applied as differences against Odoo's stock at count time, so that stock must be known.
            if ($fresh->type === SubmissionType::StockCount && ! isset($fresh->payload['snapshot_at'])) {
                throw ValidationException::withMessages(['submission' => 'Stok Odoo saat hitung ini belum terbaca. Coba lagi beberapa menit lagi.']);
            }

            $fresh->forceFill([
                'status' => SubmissionStatus::Pending,
                'payload' => [...$fresh->payload, ...$payloadChanges],
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => null,
            ])->save();

            PushSubmissionToOdoo::dispatch($fresh->id)->afterCommit();

            return $fresh;
        });
    }

    public function reject(Submission $submission, User $by, string $note): Submission
    {
        return DB::transaction(function () use ($submission, $by, $note) {
            $fresh = $this->lockHeld($submission);

            $fresh->forceFill([
                'status' => SubmissionStatus::Rejected,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ])->save();

            return $fresh;
        });
    }

    private function lockHeld(Submission $submission): Submission
    {
        $fresh = Submission::whereKey($submission->id)->lockForUpdate()->firstOrFail();

        if ($fresh->status !== SubmissionStatus::Held) {
            throw ValidationException::withMessages(['submission' => 'Input ini sudah diputuskan oleh orang lain.']);
        }

        return $fresh;
    }
}
