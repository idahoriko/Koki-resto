<?php

use App\Models\GuestOrderLine;

// Dishes out of the kitchen before the Siap saji screen existed already went to the cashier: the migration counts them
// as served when they came out, so none leaves the cashier's recap.

it('counts dishes out before Siap saji as served when they came out', function () {
    $t = makeTenant();
    $category = makeMenuCategory($t, ['station' => 'dapur']);
    $order = makeGuestOrder($t, makeDiningTable($t), [
        ['item_id' => makeMenuItem($t, ['menu_category_id' => $category->id, 'options' => []])->id, 'qty' => 1],
        ['item_id' => makeMenuItem($t, ['menu_category_id' => $category->id, 'odoo_product_id' => 900, 'name' => 'Teh', 'options' => []])->id, 'qty' => 1],
    ]);
    [$out, $cooking] = GuestOrderLine::withoutTenancy()->where('guest_order_id', $order->id)->orderBy('id')->get()->all();
    $migration = require database_path('migrations/2026_12_15_000100_add_served_to_guest_order_lines.php');

    $migration->down();
    GuestOrderLine::withoutTenancy()->whereKey($out->id)->toBase()->update(['prepared_at' => '2026-12-14 12:00:00']);
    $migration->up();

    expect(GuestOrderLine::withoutTenancy()->find($out->id))->served_at->toDateTimeString()->toBe('2026-12-14 12:00:00')->served_by->toBeNull()
        ->and(GuestOrderLine::withoutTenancy()->find($cooking->id)->served_at)->toBeNull();
});
