<?php

namespace App\Ordering;

use App\Models\ChannelPrice;
use App\Models\MenuItem;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Ojol prices. An order entered from a platform's QR (DiningTable::channel) is priced with that platform's list
 * instead of the outlet's menu: a dish without a platform price is not sold there. The price shown follows the
 * outlet's menu (with or without tax) by the same ratio as the dish's own price.
 */
class ChannelPrices
{
    public const CHANNELS = ['grabfood' => 'GrabFood', 'gofood' => 'GoFood', 'shopeefood' => 'ShopeeFood'];

    /**
     * The dishes priced for the platform (unsaved copies), without the ones it does not sell; as they are without one.
     *
     * @param  Collection<int, MenuItem>  $items
     * @return Collection<int, MenuItem>
     */
    public static function apply(Collection $items, ?string $channel): Collection
    {
        if (! $channel) {
            return $items;
        }
        $prices = ChannelPrice::where('channel', $channel)->whereIn('menu_item_id', $items->modelKeys())->get()->keyBy('menu_item_id');

        return $items->filter(fn (MenuItem $i) => isset($prices[$i->id]))->map(function (MenuItem $i) use ($prices) {
            $p = $prices[$i->id];
            $ratio = (float) $i->price > 0 ? (float) $i->display_price / (float) $i->price : 1.0;
            $extras = $p->extras ?? [];
            $copy = clone $i;
            $copy->price = Money::clean((float) $p->price);
            $copy->display_price = Money::clean((float) $p->price * $ratio);
            $copy->options = array_map(fn ($o) => [...$o, 'values' => array_map(fn ($v) => array_key_exists((string) $v['id'], $extras)
                ? [...$v, 'price_extra' => Money::clean((float) $extras[(string) $v['id']]), 'display_extra' => Money::clean((float) $extras[(string) $v['id']] * $ratio)]
                : $v, $o['values'])], $i->options ?? []);

            return $copy;
        });
    }
}
