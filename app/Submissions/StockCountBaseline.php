<?php

namespace App\Submissions;

use App\Models\Submission;
use App\Staff\SubmissionSummary;
use App\Support\Quantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Puts a stock count on the right footing before it is approved.
 *
 * A count is applied as "counted minus what Odoo had at count time". The stock read from Odoo right after the
 * count (the snapshot) misses inputs recorded before the count that were not in Odoo yet (held waste, a delivery
 * still being sent, an earlier count), and may include inputs recorded just after the count. Applying the count
 * on the raw snapshot then counts those inputs twice once they reach Odoo (the Obonk Solo pilot, 21 Nov 2026:
 * held waste of 1,4 kg came off twice and left -0,4 kg instead of 1 kg).
 *
 * So: every stock input of the outlet recorded before the count must be settled (in Odoo, or rejected) before the
 * count is approved; then the snapshot is moved to "Odoo with every input before the count and none after it".
 * Which inputs the snapshot already held is recorded by SnapshotStockCount (snapshot_sent_ids).
 *
 * "Before the count" goes by recorded_at: an input kept on a device without signal reaches the server late but
 * happened when staff recorded it. One that arrives after the count was approved is held instead (RecordSubmission).
 */
class StockCountBaseline
{
    public const STOCK_TYPES = [SubmissionType::Waste, SubmissionType::Receipt, SubmissionType::StockCount];

    private const UNSETTLED = [SubmissionStatus::Held, SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Failed];

    /** Ids of the outlet's stock inputs that are in Odoo now (for the snapshot), sorted. */
    public static function sentIds(int $outletId): array
    {
        return Submission::where('outlet_id', $outletId)
            ->whereIn('type', self::STOCK_TYPES)
            ->where('status', SubmissionStatus::Sent)
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /** Whether an input of the outlet is being written to Odoo right now (Odoo may or may not have it yet). */
    public static function writing(int $outletId): bool
    {
        return Submission::where('outlet_id', $outletId)
            ->whereIn('type', self::STOCK_TYPES)
            ->where('status', SubmissionStatus::Sending)
            ->exists();
    }

    /** @return Collection<int, Submission> inputs recorded before the count that are not settled yet */
    public function blockers(Submission $count): Collection
    {
        return Submission::where('outlet_id', $count->outlet_id)
            ->whereIn('type', self::STOCK_TYPES)
            ->whereIn('status', self::UNSETTLED)
            ->whereKeyNot($count->id)
            ->where('recorded_at', '<=', $count->recorded_at)
            ->orderBy('recorded_at')
            ->get()
            ->filter(fn (Submission $x) => self::before($x, $count))
            ->values();
    }

    /** @return list<string> the blockers in plain words for back office */
    public function blockerLabels(Submission $count): array
    {
        return $this->blockers($count)->map(fn (Submission $x) => self::describe($x).' ('.match ($x->status) {
            SubmissionStatus::Held => 'menunggu persetujuan',
            SubmissionStatus::Failed => 'gagal terkirim ke Odoo',
            default => 'sedang dikirim ke Odoo',
        }.')')->all();
    }

    /**
     * The count payload with system_qty moved from the raw snapshot (kept as snapshot_qty) to Odoo with every input
     * before the count and none after it, the differences worked out again, and the moves listed under adjustments.
     */
    public function rebased(Submission $count): array
    {
        $p = $count->payload;
        $at = Carbon::parse($p['snapshot_at']);
        $uoms = array_column($p['lines'], 'uom', 'odoo_product_id');
        $inSnapshot = isset($p['snapshot_sent_ids'])
            ? fn (Submission $x) => in_array($x->id, $p['snapshot_sent_ids'], true)
            : fn (Submission $x) => $x->sent_at !== null && $x->sent_at->lte($at);

        $shift = [];
        $adjustments = [];
        foreach ($this->candidates($count, $at) as $x) {
            $sign = match (true) {
                self::before($x, $count) && ! $inSnapshot($x) => 1,   // happened before the count, reached Odoo after the read
                ! self::before($x, $count) && $inSnapshot($x) => -1,  // happened after the count, Odoo already had it
                default => 0,
            };
            foreach ($sign ? self::effect($x) : [] as $product => $qty) {
                if (! isset($uoms[$product]) || $qty == 0) {
                    continue;
                }
                $shift[$product] = ($shift[$product] ?? 0) + $sign * $qty;
                $adjustments[] = self::describe($x).': '.self::signed($sign * $qty).' '.$uoms[$product]
                    .($sign > 0 ? ' (masuk Odoo setelah stok dibaca)' : ' (dicatat setelah hitung, sudah ada di stok yang dibaca)');
            }
        }

        $lines = array_map(fn (array $l) => [...$l, 'snapshot_qty' => $l['snapshot_qty'] ?? $l['system_qty']], $p['lines']);
        $system = [];
        foreach ($lines as $l) {
            $system[$l['odoo_product_id']] = Quantity::clean($l['snapshot_qty'] + ($shift[$l['odoo_product_id']] ?? 0));
        }

        return [...StockCountDifferences::withSystem([...$p, 'lines' => $lines], $system, $at), 'adjustments' => $adjustments];
    }

    /** Settled stock inputs of the outlet that could have landed on either side of the snapshot. */
    private function candidates(Submission $count, Carbon $snapshotAt): Collection
    {
        $margin = 60;

        return Submission::where('outlet_id', $count->outlet_id)
            ->whereIn('type', self::STOCK_TYPES)
            ->where('status', SubmissionStatus::Sent)
            ->whereKeyNot($count->id)
            ->where(fn ($q) => $q->where('sent_at', '>=', $snapshotAt->copy()->subSeconds($margin))
                ->orWhere('recorded_at', '>=', $count->recorded_at->copy()->subSeconds($margin)))
            ->orderBy('recorded_at')
            ->get();
    }

    /** Recorded before the count. Ids are time-ordered (UUIDv7), which settles inputs made in the same second. */
    private static function before(Submission $x, Submission $count): bool
    {
        return $x->recorded_at->lt($count->recorded_at)
            || ($x->recorded_at->eq($count->recorded_at) && strcmp($x->id, $count->id) < 0);
    }

    /** @return array<int, float> what the input does to the Odoo stock, per Odoo product id */
    private static function effect(Submission $x): array
    {
        $p = $x->payload;
        $out = [];
        $add = function ($product, $qty) use (&$out) {
            $out[(int) $product] = ($out[(int) $product] ?? 0) + (float) $qty;
        };

        match ($x->type) {
            SubmissionType::Waste => $add($p['odoo_product_id'], -$p['quantity']),
            SubmissionType::Receipt => array_map(fn ($l) => $add($l['product_id'], $l['received']), $p['lines'] ?? []),
            // An approved count moved Odoo by the difference it applied.
            SubmissionType::StockCount => array_map(fn ($l) => $add($l['odoo_product_id'], $l['difference'] ?? 0), $p['lines'] ?? []),
            default => null,
        };

        return $out;
    }

    /** An input in plain words for back office, e.g. "Waste Tenderloin 1,4 kg, dicatat 21/11 12.53". */
    public static function describe(Submission $x): string
    {
        $p = $x->payload;
        $what = match ($x->type) {
            SubmissionType::Waste => trim('Waste '.($p['product_name'] ?? 'bahan').' '.SubmissionSummary::qty($p['quantity'] ?? 0).' '.($p['uom'] ?? '')),
            SubmissionType::Receipt => 'Terima '.($p['origin'] ?? $p['picking_name'] ?? 'barang'),
            SubmissionType::StockCount => 'Hitung stok '.count($p['lines'] ?? []).' barang',
            default => $x->type->value,
        };

        return $what.', dicatat '.$x->recorded_at->timezone(config('app.display_timezone'))->format('j/n H.i');
    }

    private static function signed(float $qty): string
    {
        return ($qty > 0 ? '+' : '−').SubmissionSummary::qty(abs($qty));
    }
}
