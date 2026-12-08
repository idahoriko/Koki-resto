<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item on an outlet's menu, copied from its Odoo restaurant cashier (SyncMenu). Odoo stays the source of truth.
 *
 * description: what Odoo shows guests (public description, or the sales description), as plain text.
 * price: from the cashier's pricelist, before tax, as an Odoo order line takes it.
 * display_price: what guests see, with or without tax like the cashier (Outlet::pos_tax_included).
 * taxes: [{id, name, amount, included}] (percent taxes) the cashier puts on the bill, after its fiscal position.
 * product_taxes: the product's own taxes, before the fiscal position (given to a new dish modelled on this one).
 * options: no-variant attributes [{attribute_id, name, display_type, values: [{id, name, price_extra, display_extra}]}],
 * value ids being Odoo product.template.attribute.value ids for the order line.
 * sold_out_until: the service station marked it sold out, until the end of that day (local time).
 * unavailable_at/_by: the outlet's manager made it unavailable until they reopen it (Kelola menu).
 */
class MenuItem extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id', 'outlet_id', 'menu_category_id', 'odoo_product_id', 'odoo_template_id', 'name', 'description',
        'price', 'display_price', 'taxes', 'product_taxes', 'options', 'sequence', 'active', 'sold_out_until', 'unavailable_at', 'unavailable_by', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'odoo_product_id' => 'integer',
            'odoo_template_id' => 'integer',
            'price' => 'decimal:2',
            'display_price' => 'decimal:2',
            'taxes' => 'array',
            'product_taxes' => 'array',
            'options' => 'array',
            'sequence' => 'integer',
            'active' => 'boolean',
            'sold_out_until' => 'datetime',
            'unavailable_at' => 'datetime',
            'unavailable_by' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    /** Guests cannot order it: sold out for today, or unavailable until the manager reopens it. */
    public function isSoldOut(): bool
    {
        return $this->isUnavailable() || (bool) $this->sold_out_until?->isFuture();
    }

    public function isUnavailable(): bool
    {
        return $this->unavailable_at !== null;
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }
}
