<?php

namespace App\Ordering;

use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\GuestOrderLine;
use App\Models\Outlet;

/**
 * Where each table of an outlet is with its QR orders, for the Odoo cashier's floor plan (resto_bridge), the most
 * pressing first:
 * - masuk: an order waits for a waiter at the service station;
 * - konfirmasi: confirmed, nothing out of the kitchen or bar yet;
 * - masak: some dishes out, others still cooking (or out but not yet on the bill);
 * - tagihan: every dish out is on the table's bill in Odoo.
 * Orders of the last SERVICE_HOURS only; tables without any are left out. Cancelled dishes do not count.
 */
class TableStatus
{
    public const SERVICE_HOURS = 12;

    private const RANK = ['masuk' => 4, 'konfirmasi' => 3, 'masak' => 2, 'tagihan' => 1];

    /** @return array<string, array{number: int, status: string}> keyed by Odoo table id */
    public function forOutlet(Outlet $outlet): array
    {
        $orders = GuestOrder::where('outlet_id', $outlet->id)
            ->whereIn('status', [GuestOrder::WAITING, GuestOrder::CONFIRMED])
            ->where('created_at', '>=', now()->subHours(self::SERVICE_HOURS))
            ->with(['lines' => fn ($q) => $q->whereNull('cancelled_at')->where('qty', '>', 0)])
            ->get();
        $tables = DiningTable::where('outlet_id', $outlet->id)->whereNotNull('odoo_table_id')
            ->whereIn('id', $orders->pluck('dining_table_id')->unique())->get()->keyBy('id');

        $result = [];
        foreach ($orders as $order) {
            $table = $tables[$order->dining_table_id] ?? null;
            $status = $table ? self::status($order) : null;
            if (! $status) {
                continue;
            }
            $key = (string) $table->odoo_table_id;
            if (! isset($result[$key]) || self::RANK[$status] > self::RANK[$result[$key]['status']]) {
                $result[$key] = ['number' => $table->number, 'status' => $status];
            }
        }
        ksort($result);

        return $result;
    }

    private static function status(GuestOrder $order): ?string
    {
        if ($order->status === GuestOrder::WAITING) {
            return 'masuk';
        }
        $lines = $order->lines;
        if ($lines->isEmpty()) {
            return null;
        }
        $out = $lines->filter(fn (GuestOrderLine $l) => $l->prepared_at !== null);
        if ($out->isEmpty()) {
            return 'konfirmasi';
        }

        return $out->count() === $lines->count() && $lines->every(fn (GuestOrderLine $l) => $l->billed_at !== null) ? 'tagihan' : 'masak';
    }
}
