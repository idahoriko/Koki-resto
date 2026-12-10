<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One bill of a table in use: number 1 is the table's bill, a higher number a bill the waiter split off for guests
 * paying apart. In Odoo it is one POS order (odoo_order_uuid, set when its first dishes reach the cashier); for a
 * cashier copying by hand it is one bill on the cashier's recap. paid_at: the cashier marked it paid.
 */
class TableBill extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'outlet_id', 'table_session_id', 'number', 'uuid', 'odoo_order_uuid', 'paid_at', 'paid_by'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'paid_at' => 'datetime'];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'table_session_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(GuestOrder::class)->orderBy('id');
    }

    public function label(): string
    {
        return $this->number === 1 ? 'Tagihan 1' : "Tagihan {$this->number}";
    }
}
