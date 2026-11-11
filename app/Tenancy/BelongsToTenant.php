<?php

namespace App\Tenancy;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function ($model) {
            $tenant = app(CurrentTenant::class);

            if ($model->tenant_id === null) {
                if (! $tenant->has()) {
                    throw new LogicException('Cannot create '.static::class.' without a tenant in context.');
                }
                $model->tenant_id = $tenant->id();
            } elseif ($tenant->has() && $model->tenant_id !== $tenant->id()) {
                throw new LogicException('Cannot create '.static::class.' for another tenant.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Explicit escape hatch for jobs and platform admin code. Always re-scope by hand.
     */
    public static function withoutTenancy(): Builder
    {
        return static::query()->withoutGlobalScope(TenantScope::class);
    }
}
