<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An open Odoo receipt for one outlet (a delivery the outlet is waiting for), copied from Odoo by
 * SyncExpectedReceipts. Lines: [{move_id, product_id, product, uom, ordered}] with Odoo ids.
 */
class ExpectedReceipt extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'outlet_id', 'odoo_picking_id', 'name', 'origin', 'supplier',
        'scheduled_at', 'lines', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'odoo_picking_id' => 'integer',
            'lines' => 'array',
            'scheduled_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /** Deliveries of this outlet that nobody has recorded yet. */
    public function scopeOpenFor(Builder $query, int $outletId): Builder
    {
        return $query->where('outlet_id', $outletId)->whereNull('submission_id');
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }
}
