<?php

namespace App\Jobs;

use App\Models\Submission;
use App\Odoo\Readers\OutletStock;
use App\Submissions\StockCountDifferences;
use App\Submissions\SubmissionStatus;
use App\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Right after staff send a (blind) stock count, reads what Odoo had at the outlet at that moment, so back office
 * sees the differences and approval applies them. Runs once per count; reads only, never writes to Odoo.
 */
class SnapshotStockCount implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public string $submissionId) {}

    public function uniqueId(): string
    {
        return 'snapshot-'.$this->submissionId;
    }

    /** @return list<int> seconds */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(CurrentTenant $tenant, OutletStock $stock): void
    {
        // Jobs have no logged-in user, so load without the tenant scope, then pin the tenant.
        $submission = Submission::withoutTenancy()->findOrFail($this->submissionId);

        $tenant->run($submission->tenant_id, function () use ($submission, $stock) {
            if (! $this->stillNeeded($submission)) {
                return;
            }

            $at = now();
            $system = $stock->quantities($submission->outlet, array_column($submission->payload['lines'], 'odoo_product_id'));

            DB::transaction(function () use ($submission, $system, $at) {
                $fresh = Submission::whereKey($submission->id)->lockForUpdate()->first();
                if ($fresh && $this->stillNeeded($fresh)) {
                    $fresh->forceFill(['payload' => StockCountDifferences::withSystem($fresh->payload, $system, $at)])->save();
                }
            });
        });
    }

    private function stillNeeded(Submission $s): bool
    {
        return $s->status === SubmissionStatus::Held && ! isset($s->payload['snapshot_at']);
    }
}
