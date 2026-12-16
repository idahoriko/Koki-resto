<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shift of an outlet, from when its manager (staff role lead) opened it until they closed it
 * (App\Shifts\OutletShifts). One open shift per outlet: open_outlet_id is the outlet's id while open, null after.
 *
 * close_warnings: what was still open when it was closed, as the manager was warned:
 * [{key, label, count, items: [string]}] (App\Shifts\OutletShifts::openItems).
 */
class OutletShift extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'outlet_id', 'open_outlet_id', 'opened_at', 'opened_by', 'closed_at', 'closed_by', 'close_note', 'close_warnings'];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'close_warnings' => 'array',
        ];
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('closed_at');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'opened_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'closed_by');
    }
}
