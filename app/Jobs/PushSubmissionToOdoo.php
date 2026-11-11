<?php

namespace App\Jobs;

use App\Models\Submission;
use App\Odoo\OdooGateway;
use App\Odoo\Writers\WriterRegistry;
use App\Submissions\SubmissionStatus;
use App\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class PushSubmissionToOdoo implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public string $submissionId) {}

    public function uniqueId(): string
    {
        return $this->submissionId;
    }

    /** @return list<int> seconds */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(CurrentTenant $tenant, OdooGateway $odoo, WriterRegistry $writers): void
    {
        // Jobs have no logged-in user, so load without the tenant scope, then pin the tenant.
        $submission = Submission::withoutTenancy()->findOrFail($this->submissionId);

        $tenant->run($submission->tenant_id, function () use ($submission, $odoo, $writers) {
            if (in_array($submission->status, [SubmissionStatus::Sent, SubmissionStatus::Held, SubmissionStatus::Rejected], true)) {
                return;
            }

            $submission->forceFill([
                'status' => SubmissionStatus::Sending,
                'attempts' => $submission->attempts + 1,
            ])->save();

            $result = $writers->for($submission->type)->write($submission, $odoo);

            $submission->forceFill([
                'status' => SubmissionStatus::Sent,
                'odoo_model' => $result->model,
                'odoo_id' => $result->id,
                'odoo_name' => $result->name,
                'last_error' => null,
                'sent_at' => now(),
            ])->save();
        });
    }

    public function failed(?Throwable $e): void
    {
        Submission::withoutTenancy()->whereKey($this->submissionId)->update([
            'status' => SubmissionStatus::Failed->value,
            'last_error' => $e?->getMessage(),
        ]);
    }
}
