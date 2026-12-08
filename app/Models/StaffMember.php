<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StaffMember extends Model
{
    use BelongsToTenant;

    /** Roles the staff screens know, with the label staff and back office see. */
    public const ROLES = [
        'kitchen' => 'Dapur',
        'warehouse' => 'Gudang',
        'bar' => 'Bar',
        'service' => 'Pelayan',
        'lead' => 'Kepala outlet (manager)',
    ];

    /** The outlet's manager: approves cancelling dishes on a bill, keeps the tables and menu from the staff screens. */
    public const MANAGER_ROLE = 'lead';

    protected $fillable = ['tenant_id', 'outlet_id', 'name', 'role', 'pin_hash', 'active'];

    protected $hidden = ['pin_hash'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'pin_hash' => 'hashed', 'pin_changed_at' => 'datetime'];
    }

    public function isManager(): bool
    {
        return $this->role === self::MANAGER_ROLE;
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /**
     * Sets a random 4-digit PIN (not saved yet) and returns it, to be shown once. Sessions started before now end,
     * so whoever knew the old PIN is signed out of every device.
     */
    public function newPin(): string
    {
        $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $this->forceFill(['pin_hash' => $pin, 'pin_changed_at' => now()]);

        return $pin;
    }
}
