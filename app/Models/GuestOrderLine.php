<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One dish of a guest order, as the menu was when the guest ordered. It keeps what the table's bill in Odoo POS
 * needs later: the product, price before tax with the chosen options, the option value ids
 * (product.template.attribute.value) and a uuid of its own, so sending it again updates instead of duplicating.
 *
 * price / display_price: per unit, options included; display_price is what the guest saw (tax as the cashier shows).
 * options: [{name, value_id, value, price_extra, display_extra}].
 * qty: what the service station confirmed; ordered_qty: what the guest asked for.
 * station: the kitchen or the bar screen (its menu category's when ordered); prepared_at/by: marked out there.
 * served_at/by: a waiter took it to the table ("Diantar" on the Siap saji screen); only then does it reach the cashier.
 * cancelled_at: every portion cancelled (GuestOrderCancellation keeps who, why and how many).
 * bill_submission_id: the queued table bill (Submission table_bill) that puts it on the table's bill in Odoo POS;
 * billed_at, odoo_order_id, odoo_line_id: it is there (App\Odoo\Writers\TableBillWriter).
 * cashier_qty, cashier_entered_at/by: for an order billed by hand (GuestOrder::manual_bill), the portions the cashier
 * says are on their bill, from the cashier's recap (App\Ordering\CashierRecap).
 */
class GuestOrderLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'guest_order_id', 'menu_item_id', 'odoo_product_id', 'uuid', 'name', 'qty', 'ordered_qty', 'price', 'display_price', 'options', 'note', 'added_by',
        'station', 'prepared_at', 'prepared_by', 'served_at', 'served_by', 'cancelled_at', 'bill_submission_id', 'billed_at', 'odoo_order_id', 'odoo_line_id',
        'cashier_qty', 'cashier_entered_at', 'cashier_entered_by',
    ];

    protected function casts(): array
    {
        return [
            'odoo_product_id' => 'integer',
            'qty' => 'integer',
            'ordered_qty' => 'integer',
            'added_by' => 'integer',
            'price' => 'decimal:2',
            'display_price' => 'decimal:2',
            'options' => 'array',
            'prepared_at' => 'datetime',
            'served_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'billed_at' => 'datetime',
            'odoo_order_id' => 'integer',
            'odoo_line_id' => 'integer',
            'cashier_qty' => 'integer',
            'cashier_entered_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(GuestOrder::class, 'guest_order_id');
    }

    /**
     * Whether cancelling the dish needs the manager's PIN: it is on the Odoo bill, out of the kitchen (waiting to be
     * served, or served and billed by hand), or already entered at the cashier. A dish served whose Odoo table bill is
     * still on its way is not: it can be put back on the Siap saji screen first.
     */
    public function onBill(): bool
    {
        if ($this->qty <= 0) {
            return false;
        }

        return $this->billed_at !== null
            || ($this->prepared_at !== null && $this->bill_submission_id === null)
            || ($this->order->manual_bill && (int) $this->cashier_qty > 0);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}
