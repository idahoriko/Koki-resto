<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffMember extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'outlet_id', 'name', 'role', 'pin_hash', 'active'];

    protected $hidden = ['pin_hash'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'pin_hash' => 'hashed'];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }
}
