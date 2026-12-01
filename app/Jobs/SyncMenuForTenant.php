<?php

namespace App\Jobs;

use App\Odoo\Sync\SyncMenu;
use App\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Back office's "Sinkron dari Odoo" button: refreshes the tenant's menu and tables now instead of at the next schedule. */
class SyncMenuForTenant implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return 'menu-sync-'.$this->tenantId;
    }

    public function handle(SyncMenu $sync, CurrentTenant $tenant): void
    {
        $tenant->run($this->tenantId, fn () => $sync->forTenant());
    }
}
