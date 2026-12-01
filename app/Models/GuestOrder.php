<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order a guest sent from the QR on their table (App\Ordering\PlaceGuestOrder). It waits for the service
 * station to confirm it with the guest before the kitchen sees it. client_ref comes from the guest's phone, so
 * sending the same order twice (a retry on a weak signal) keeps one order. distance_m is how far the phone said it
 * was from the outlet when the outlet checks locations; the phone's coordinates are not kept.
 */
class GuestOrder extends Model
{
    use BelongsToTenant;

    public const WAITING = 'waiting';

    protected $fillable = ['tenant_id', 'outlet_id', 'dining_table_id', 'client_ref', 'status', 'item_count', 'total', 'distance_m', 'location_accuracy_m'];

    protected function casts(): array
    {
        return [
            'item_count' => 'integer',
            'total' => 'decimal:2',
            'distance_m' => 'integer',
            'location_accuracy_m' => 'integer',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GuestOrderLine::class)->orderBy('id');
    }
}
