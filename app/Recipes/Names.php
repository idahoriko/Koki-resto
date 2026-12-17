<?php

namespace App\Recipes;

/**
 * Ingredient and recipe names compared as the files and Odoo write them: upper case without punctuation, and
 * without an outlet tag Odoo 12 put on its own copies of a product ("AJINOMOTO PACK 1 KG (SOLO)").
 */
final class Names
{
    private const PLACE_TAG = '/\((?:SOLO|DP SOLO|JKT|G\.?\s?JKT|JAKARTA|BALI|CRB|CIREBON|BUARAN|JATIWARINGIN|KARTINI|BATAM|PUSAT|DP)\)/';

    public static function key(string $name): string
    {
        $name = preg_replace(self::PLACE_TAG, ' ', mb_strtoupper($name));

        return trim(preg_replace('/[^A-Z0-9]+/', ' ', (string) $name));
    }

    /** The key without trailing amounts and units: "MIX VEGIE GR" => "MIX VEGIE", "AIR PUTIH 1 ML" => "AIR PUTIH". */
    public static function base(string $key): string
    {
        $words = explode(' ', $key);
        while (count($words) > 1 && (is_numeric(end($words)) || Units::isUnitWord(end($words)))) {
            array_pop($words);
        }

        return implode(' ', $words);
    }

    /**
     * The base keys a recipe is known by: its whole name, and each part of a name the file joined from several titles
     * ("SAUCE SALMON · SAUS LEMON" is also SAUS LEMON), without a trailing note in brackets.
     *
     * @return array<int, string>
     */
    public static function bases(string $name): array
    {
        $parts = explode(' · ', $name);
        $bases = [self::base(self::key($name))];
        foreach (count($parts) > 1 ? array_reverse($parts) : [] as $part) {
            $bases[] = self::base(self::key(preg_replace('/\s*\([^)]*\)\s*$/', '', $part)));
        }

        return array_values(array_unique(array_filter($bases)));
    }

    /** Whether $needle (a choice such as "Black Pepper") is written in $haystack, as words or run together. */
    public static function mentions(string $haystack, string $needle): bool
    {
        $needle = self::key($needle);
        if ($needle === '') {
            return false;
        }
        $haystack = self::key($haystack);
        if (str_contains(" {$haystack} ", " {$needle} ")) {
            return true;
        }

        return str_contains($needle, ' ') && str_contains(str_replace(' ', '', $haystack), str_replace(' ', '', $needle));
    }
}
