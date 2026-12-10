<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dish's price on an ojol platform (App\Ordering\ChannelPrices::CHANNELS), before tax like menu_items.price, and the
 * extra per option value (extras: {value id: extra before tax}; values not listed keep the menu's extra).
 */
class ChannelPrice extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'outlet_id', 'menu_item_id', 'channel', 'price', 'extras'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'extras' => 'array'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'menu_item_id');
    }
}
