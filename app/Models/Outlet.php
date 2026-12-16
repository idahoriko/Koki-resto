<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Outlet extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id', 'name', 'brand', 'odoo_company_id', 'odoo_pos_company_id',
        'odoo_warehouse_id', 'odoo_stock_location_id', 'odoo_scrap_location_id',
    ];

    protected function casts(): array
    {
        return [
            'odoo_company_id' => 'integer',
            'odoo_pos_company_id' => 'integer',
            'odoo_pos_config_id' => 'integer',
            'odoo_fiscal_position_id' => 'integer',
            'pos_tax_included' => 'boolean',
            'qr_ordering' => 'boolean',
            'bills_to_odoo' => 'boolean',
            'kitchen_tickets' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
            'order_radius_m' => 'integer',
            'odoo_warehouse_id' => 'integer',
            'odoo_stock_location_id' => 'integer',
            'odoo_scrap_location_id' => 'integer',
        ];
    }

    /**
     * Whether dishes out of the kitchen go on the table's bill in the outlet's Odoo cashier. Off while the cashier
     * still works in another system and copies orders by hand from the cashier's recap (Obonk Solo on Odoo 12).
     */
    public function billsToOdoo(): bool
    {
        return $this->bills_to_odoo && $this->odoo_pos_config_id;
    }

    /** Whether orders from the QR are checked against the outlet's location. */
    public function checksOrderLocation(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
