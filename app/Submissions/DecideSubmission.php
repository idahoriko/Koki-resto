<?php

namespace App\Submissions;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\ExpectedReceipt;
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
    public function __construct(private StockCountBaseline $baseline) {}

    public function approve(Submission $submission, User $by, array $payloadChanges = []): Submission
    {
        return DB::transaction(function () use ($submission, $by, $payloadChanges) {
            $fresh = $this->lockHeld($submission);

            // The count is applied as differences against Odoo's stock at count time, so that stock must be known,
            // every stock input recorded before it must be settled, and the difference is worked out on that basis.
            if ($fresh->type === SubmissionType::StockCount) {
                if (! isset($fresh->payload['snapshot_at'])) {
                    throw ValidationException::withMessages(['submission' => 'Stok Odoo saat hitung ini belum terbaca. Coba lagi beberapa menit lagi.']);
                }
                if ($blockers = $this->baseline->blockerLabels($fresh)) {
                    throw ValidationException::withMessages(['submission' => 'Putuskan dulu input yang dicatat sebelum hitung ini: '.implode('; ', $blockers).'.']);
                }
                $payloadChanges = [...$this->baseline->rebased($fresh), ...$payloadChanges];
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

            // A held delivery (recorded before an approved count) goes back to the open list, so it can be
            // recorded again once back office has sorted it out.
            if ($fresh->type === SubmissionType::Receipt) {
                ExpectedReceipt::where('submission_id', $fresh->id)->update(['submission_id' => null]);
            }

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
