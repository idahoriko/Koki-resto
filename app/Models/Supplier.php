<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * An Odoo supplier, copied by SyncSuppliers. odoo_company_ids lists the outlet companies whose
 * record rules show this partner in Odoo, so an RFQ for an outlet only uses a supplier it can buy from.
 */
class Supplier extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'odoo_partner_id', 'name', 'odoo_company_ids', 'synced_at'];

    protected function casts(): array
    {
        return [
            'odoo_partner_id' => 'integer',
            'odoo_company_ids' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    public function availableTo(Outlet $outlet): bool
    {
        return $outlet->odoo_company_id !== null && in_array((int) $outlet->odoo_company_id, $this->odoo_company_ids, true);
    }

    /** @return Collection<int, Supplier> suppliers the outlet's Odoo company can buy from, by name */
    public static function forOutlet(Outlet $outlet): Collection
    {
        return static::orderBy('name')->get()->filter->availableTo($outlet)->values();
    }
}
