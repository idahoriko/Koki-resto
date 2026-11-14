<?php

namespace App\Support;

final class Quantity
{
    /** Rounds to 3 decimals (grams, millilitres) and stores whole numbers as integers: 5 instead of 5.0. */
    public static function clean(float|int|string|null $value): int|float
    {
        $rounded = round((float) $value, 3);

        return $rounded == (int) $rounded ? (int) $rounded : $rounded;
    }
}
