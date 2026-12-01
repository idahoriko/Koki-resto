<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One cancellation of a guest order or of portions of a dish, for the cancellations report (App\Ordering\CancelGuestOrder).
 *
 * stage: tamu (the guest, before the kitchen), pelayan (refused by the service station), dapur (the kitchen or bar,
 * before the dish was out), kasir (on the bill, with a manager's PIN), kasir_odoo (deleted straight in the Odoo
 * cashier, without approval). value: display price × qty, what the guest would have paid.
 */
class GuestOrderCancellation extends Model
{
    use BelongsToTenant;

    public const STAGES = [
        'tamu' => 'Dibatalkan tamu',
        'pelayan' => 'Ditolak pelayan',
        'dapur' => 'Dibatalkan dapur/bar',
        'kasir' => 'Dibatalkan di kasir (disetujui manager)',
        'kasir_odoo' => 'Dihapus langsung di kasir Odoo',
    ];

    protected $fillable = [
        'tenant_id', 'outlet_id', 'guest_order_id', 'guest_order_line_id', 'stage', 'name', 'qty', 'value', 'reason',
        'cancelled_by', 'approved_by', 'submission_id', 'happened_at',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'value' => 'decimal:2',
            'happened_at' => 'datetime',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(GuestOrder::class, 'guest_order_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'cancelled_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'approved_by');
    }
}
