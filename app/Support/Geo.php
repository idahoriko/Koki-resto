<?php

namespace App\Support;

final class Geo
{
    private const EARTH_RADIUS_M = 6371000;

    /** Distance in meters between two points (haversine). */
    public static function meters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1, sqrt($a)));
    }

    /** 56 m, 1,1 km, 23 km. */
    public static function readable(float $meters): string
    {
        if ($meters < 1000) {
            return round($meters).' m';
        }

        return number_format($meters / 1000, $meters < 10000 ? 1 : 0, ',', '.').' km';
    }
}
