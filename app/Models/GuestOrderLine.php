<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One dish of a guest order, as the menu was when the guest ordered. It keeps what the table's bill in Odoo POS
 * needs later: the product, price before tax with the chosen options, the option value ids
 * (product.template.attribute.value) and a uuid of its own, so sending it again updates instead of duplicating.
 *
 * price / display_price: per unit, options included; display_price is what the guest saw (tax as the cashier shows).
 * options: [{name, value_id, value, price_extra, display_extra}].
 * qty: what the service station confirmed; ordered_qty: what the guest asked for.
 */
class GuestOrderLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'guest_order_id', 'menu_item_id', 'odoo_product_id', 'uuid', 'name', 'qty', 'ordered_qty', 'price', 'display_price', 'options', 'note',
    ];

    protected function casts(): array
    {
        return [
            'odoo_product_id' => 'integer',
            'qty' => 'integer',
            'ordered_qty' => 'integer',
            'price' => 'decimal:2',
            'display_price' => 'decimal:2',
            'options' => 'array',
        ];
    }
}
