<?php

namespace App\Support;

final class Money
{
    /** Rounds to whole cents and keeps whole rupiah as integers: 196900 instead of 196900.0 or "196900.00". */
    public static function clean(float|int|string|null $value): int|float
    {
        $rounded = round((float) $value, 2);

        return $rounded == (int) $rounded ? (int) $rounded : $rounded;
    }
}
