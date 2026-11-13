<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Local copy of an Odoo product. Odoo stays the source of truth; this is refreshed by sync. */
class Product extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = ['tenant_id', 'odoo_product_id', 'name', 'uom', 'unit_cost', 'category', 'active'];

    protected function casts(): array
    {
        return ['unit_cost' => 'decimal:4', 'active' => 'boolean'];
    }
}
