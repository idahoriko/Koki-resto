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
            'pos_tax_included' => 'boolean',
            'odoo_warehouse_id' => 'integer',
            'odoo_stock_location_id' => 'integer',
            'odoo_scrap_location_id' => 'integer',
        ];
    }
}
