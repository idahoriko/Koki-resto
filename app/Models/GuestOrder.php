<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order a guest sent from the QR on their table (App\Ordering\PlaceGuestOrder). It waits for the service
 * station to confirm it with the guest before the kitchen sees it. client_ref comes from the guest's phone, so
 * sending the same order twice (a retry on a weak signal) keeps one order. distance_m is how far the phone said it
 * was from the outlet when the outlet checks locations; the phone's coordinates are not kept.
 *
 * waiting → confirmed (the service station checked it with the guest; the kitchen makes it) or rejected
 * (decision_note says why, and the guest sees it). App\Ordering\DecideGuestOrder.
 *
 * manual_bill: confirmed while the outlet did not send bills to Odoo (Outlet::billsToOdoo), so the cashier copies it
 * from the cashier's recap by hand; it stays that way when the outlet switches, so nothing is billed twice.
 *
 * kitchen_tickets: confirmed while the outlet printed kitchen and bar tickets (KitchenTickets) instead of the screens:
 * its dishes wait on the Siap saji screen from confirmation, as "Sedang dibuat", until served.
 */
class GuestOrder extends Model
{
    use BelongsToTenant;

    public const WAITING = 'waiting';

    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    /** Cancelled by the guest before the service station confirmed it. */
    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'tenant_id', 'outlet_id', 'dining_table_id', 'channel', 'table_bill_id', 'ordered_table_id', 'customer_id', 'customer_name', 'customer_phone', 'client_ref', 'status', 'revision', 'revised_at', 'manual_bill', 'kitchen_tickets', 'item_count', 'total', 'distance_m', 'location_accuracy_m',
        'decided_by', 'decided_at', 'decision_note',
    ];

    protected function casts(): array
    {
        return [
            'manual_bill' => 'boolean',
            'kitchen_tickets' => 'boolean',
            'revision' => 'integer',
            'revised_at' => 'datetime',
            'item_count' => 'integer',
            'total' => 'decimal:2',
            'distance_m' => 'integer',
            'location_accuracy_m' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    /** Orders at this table, and those ordered from its QR by guests who moved to another table since. */
    public function scopeAtTable(Builder $query, DiningTable $table): void
    {
        $query->where(fn ($q) => $q->where('dining_table_id', $table->id)->orWhere('ordered_table_id', $table->id));
    }

    /** Where the order is served, as staff read it: "Meja 5", or "Take Away · Budi" for a take away order, "GoFood · F-123" for an ojol one. */
    public function place(): string
    {
        // Inside the model, $this->table is Eloquent's table name, not the relation.
        $table = $this->getRelationValue('table');

        return $table->takeaway ? $table->label().' · '.($this->customer_name ?: "#{$this->id}") : $table->label();
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    /** The bill of the table in use this order went on when confirmed (App\Ordering\TableOccupancy). */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(TableBill::class, 'table_bill_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'decided_by');
    }

    public function cancellations(): HasMany
    {
        return $this->hasMany(GuestOrderCancellation::class)->orderBy('id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GuestOrderLine::class)->orderBy('id');
    }
}
