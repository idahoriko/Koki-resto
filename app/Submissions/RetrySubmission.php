<?php

namespace App\Submissions;

use App\Jobs\PushSubmissionToOdoo;
use App\Models\Submission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sends an input that failed to reach Odoo once more, from the back office home. Safe to repeat: every writer
 * looks for the document it already made (APP:<uuid>) before making one. The row is locked and re-checked so a
 * double click queues it once; the last error stays until the input is sent.
 */
class RetrySubmission
{
    public function handle(Submission $submission): Submission
    {
        return DB::transaction(function () use ($submission) {
            $fresh = Submission::whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== SubmissionStatus::Failed) {
                throw ValidationException::withMessages(['submission' => 'Input ini sudah dikirim ulang atau sudah tercatat di Odoo.']);
            }

            $fresh->forceFill(['status' => SubmissionStatus::Pending])->save();
            PushSubmissionToOdoo::dispatch($fresh->id)->afterCommit();

            return $fresh;
        });
    }
}
