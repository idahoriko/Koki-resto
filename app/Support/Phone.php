<?php

namespace App\Support;

/** Indonesian mobile numbers as typed by guests (0812…, +62 812…, 812…), kept as 62 followed by digits. */
class Phone
{
    public static function normalize(?string $typed): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $typed);
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }

        return preg_match('/^628\d{7,12}$/', $digits) ? $digits : null;
    }
}
