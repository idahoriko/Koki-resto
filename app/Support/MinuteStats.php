<?php

namespace App\Support;

use Illuminate\Support\Collection;

/** Minutes between two moments, and their median, 90th percentile (nearest rank) and longest, for the service reports. */
final class MinuteStats
{
    /**
     * @param  Collection<int, float|int>  $minutes
     * @return array{count: int, median: float|int|null, p90: float|int|null, max: float|int|null}
     */
    public static function of(Collection $minutes): array
    {
        $sorted = $minutes->sort()->values();
        $n = $sorted->count();
        if ($n === 0) {
            return ['count' => 0, 'median' => null, 'p90' => null, 'max' => null];
        }

        $median = $n % 2 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2;

        return [
            'count' => $n,
            'median' => self::round($median),
            // Nearest rank: nine in ten were at or below this.
            'p90' => self::round($sorted[(int) ceil(0.9 * $n) - 1]),
            'max' => self::round($sorted->last()),
        ];
    }

    /** Minutes from one moment to a later one, to a tenth (never below zero). */
    public static function between($from, $to): float|int
    {
        return self::round(max(0, $from->diffInSeconds($to, false)) / 60);
    }

    public static function round(float|int $minutes): float|int
    {
        $r = round($minutes, 1);

        return $r == (int) $r ? (int) $r : $r;
    }
}
