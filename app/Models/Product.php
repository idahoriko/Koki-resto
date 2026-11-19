<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Local copy of an Odoo product (SyncProducts). Odoo stays the source of truth.
 *
 * odoo_company_ids: outlet companies that may use it in Odoo (null = all, e.g. seeded rows).
 * costs: cost per outlet company, as Odoo keeps standard_price per company; unit_cost is the fallback
 * (the parent company's cost, else the average outlet cost) for an outlet whose company has none.
 */
class Product extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id', 'odoo_product_id', 'name', 'uom', 'unit_cost', 'costs', 'category',
        'purchasable', 'odoo_company_ids', 'active', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'unit_cost' => 'decimal:4',
            'costs' => 'array',
            'purchasable' => 'boolean',
            'odoo_company_ids' => 'array',
            'active' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    /** Products the outlet's Odoo company may use (scrap, count, buy). */
    public function scopeAvailableTo(Builder $query, Outlet $outlet): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('odoo_company_ids')
            ->when($outlet->odoo_company_id, fn (Builder $q, $company) => $q->orWhereJsonContains('odoo_company_ids', (int) $company)));
    }

    /** What one unit costs at this outlet, for waste values, count differences and request estimates. */
    public function costFor(Outlet $outlet): float
    {
        $own = $outlet->odoo_company_id ? ($this->costs[$outlet->odoo_company_id] ?? null) : null;

        return (float) ($own ?: $this->unit_cost);
    }
}
