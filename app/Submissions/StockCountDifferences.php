<?php

namespace App\Submissions;

use App\Support\Quantity;
use Carbon\CarbonInterface;

/**
 * Adds the stock Odoo had at count time to a stock count payload, with the difference per item and its value
 * (from the server-side unit cost). A line is flagged when it differs more than config('odoo.count_flag_percent')
 * from Odoo, or when Odoo had none and something was counted.
 */
class StockCountDifferences
{
    /** @param array<int, float|int> $system Odoo on-hand quantity per Odoo product id */
    public static function withSystem(array $payload, array $system, CarbonInterface $at): array
    {
        $limit = (float) config('odoo.count_flag_percent');

        $lines = array_map(function (array $line) use ($system, $limit) {
            $sys = Quantity::clean($system[$line['odoo_product_id']] ?? 0);
            $diff = Quantity::clean($line['counted'] - $sys);
            $percent = $sys != 0 ? Quantity::clean(round($diff / abs($sys) * 100, 1)) : null;

            return [
                ...$line,
                'system_qty' => $sys,
                'difference' => $diff,
                'value_difference' => (int) round($diff * (float) $line['unit_cost']),
                'percent' => $percent,
                'flagged' => $percent === null ? $diff != 0 : abs($percent) > $limit,
            ];
        }, $payload['lines']);

        return [
            ...$payload,
            'lines' => $lines,
            'total_value_difference' => array_sum(array_column($lines, 'value_difference')),
            'flagged' => count(array_filter($lines, fn ($l) => $l['flagged'])),
            'snapshot_at' => $at->toIso8601String(),
        ];
    }
}
