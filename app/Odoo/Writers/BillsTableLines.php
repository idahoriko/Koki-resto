<?php

namespace App\Odoo\Writers;

use App\Models\GuestOrderLine;
use App\Odoo\OdooException;

/**
 * An Odoo POS order line as the cashier makes it, for a guest order line: price before tax with the options'
 * extras, the product's taxes, the chosen option values, and subtotals with and without tax.
 */
trait BillsTableLines
{
    /** @return array<string, mixed> */
    protected function lineValues(GuestOrderLine $line, ?int $qty = null): array
    {
        $qty ??= $line->qty;
        $taxes = $line->menuItem?->taxes ?? throw new OdooException("{$line->name} sudah tidak ada di menu; pajaknya tidak diketahui.");
        $included = array_sum(array_map(fn ($t) => $t['included'] ? $t['amount'] : 0, $taxes)) / 100;
        $excluded = array_sum(array_map(fn ($t) => $t['included'] ? 0 : $t['amount'], $taxes)) / 100;
        $untaxed = (float) $line->price * $qty / (1 + $included);
        $values = array_column($line->options, 'value');

        return array_filter([
            'product_id' => $line->odoo_product_id,
            'qty' => $qty,
            'price_unit' => (float) $line->price,
            'discount' => 0,
            'price_subtotal' => round($untaxed, 2),
            'price_subtotal_incl' => round($untaxed * (1 + $included + $excluded), 2),
            'tax_ids' => [[6, 0, array_map(fn ($t) => (int) $t['id'], $taxes)]],
            'attribute_value_ids' => [[6, 0, array_map(fn ($o) => (int) $o['value_id'], $line->options)]],
            'full_product_name' => $values ? "{$line->name} (".implode(', ', $values).')' : $line->name,
            'uuid' => $line->uuid,
            'note' => $line->note,
        ], fn ($v) => $v !== null);
    }
}
