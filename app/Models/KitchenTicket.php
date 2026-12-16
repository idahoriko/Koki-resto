<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A ticket for one station's receipt printer (App\Ordering\KitchenTickets), kept until the station's printer device
 * says it printed it, so a printer that was off or out of range prints what it missed when it is back.
 *
 * kind: order (confirmed), cancel (portions cancelled before served), reprint (asked at the service station).
 * payload: {place, guest, number, time, waiter, lines: [{name, qty, options, note}], reason} as printed.
 */
class KitchenTicket extends Model
{
    use BelongsToTenant;

    public const KINDS = ['order', 'cancel', 'reprint'];

    protected $fillable = ['tenant_id', 'outlet_id', 'guest_order_id', 'station', 'kind', 'payload', 'printed_at', 'printed_by'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'printed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(GuestOrder::class, 'guest_order_id');
    }
}
