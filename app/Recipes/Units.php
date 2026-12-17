<?php

namespace App\Recipes;

/**
 * Units as the recipe files write them (GR, ML, PORSI, BTR ...) and as Odoo products carry them (kg, L, pcs, porsi).
 * Mass and volume convert within themselves, and into each other at 1 g = 1 ml (flagged as an estimate); pieces and
 * portions count alike. Other units (butir, ikat, sachet ...) only equal themselves: back office gives the product
 * amount per unit in Pencocokan bahan.
 */
final class Units
{
    /** @var array<string, array{0: string, 1: float}> unit => [family, size in the family's base unit] */
    private const SIZES = [
        'g' => ['mass', 1], 'kg' => ['mass', 1000], 'ons' => ['mass', 100],
        'ml' => ['volume', 1], 'l' => ['volume', 1000],
        'pcs' => ['each', 1], 'porsi' => ['each', 1],
    ];

    private const ALIASES = [
        'G' => 'g', 'GR' => 'g', 'GRM' => 'g', 'GRAM' => 'g', 'GRAMS' => 'g', 'KG' => 'kg', 'KILO' => 'kg', 'KILOGRAM' => 'kg', 'ONS' => 'ons',
        'ML' => 'ml', 'CC' => 'ml', 'L' => 'l', 'LT' => 'l', 'LTR' => 'l', 'LITER' => 'l', 'LITRE' => 'l',
        'PCS' => 'pcs', 'PC' => 'pcs', 'BUAH' => 'pcs', 'BH' => 'pcs', 'BIJI' => 'pcs', 'UNIT' => 'pcs', 'UNITS' => 'pcs',
        'PORSI' => 'porsi', 'PRS' => 'porsi', 'PORTION' => 'porsi',
        'BTR' => 'butir', 'BUTIR' => 'butir', 'BTG' => 'batang', 'BATANG' => 'batang', 'PTG' => 'potong', 'POTONG' => 'potong',
        'LBR' => 'lembar', 'LEMBAR' => 'lembar', 'IKAT' => 'ikat', 'SACHET' => 'sachet', 'SCHT' => 'sachet', 'SACH' => 'sachet',
        'PACK' => 'pack', 'PAK' => 'pack', 'PCK' => 'pack', 'BOTOL' => 'botol', 'BTL' => 'botol', 'KALENG' => 'kaleng', 'KLG' => 'kaleng',
        'EKOR' => 'ekor', 'TABUNG' => 'tabung', 'KARUNG' => 'karung', 'KOTAK' => 'kotak', 'TUSUK' => 'tusuk', 'BUNGKUS' => 'bungkus',
        'BKS' => 'bungkus', 'SDM' => 'sdm', 'SDT' => 'sdt', 'SCOOP' => 'scoop', 'GELAS' => 'gelas', 'CUP' => 'cup', 'SLICE' => 'slice',
    ];

    /** Units back office picks a recipe's yield from. */
    public const CHOICES = ['porsi', 'pcs', 'g', 'kg', 'ml', 'l', 'ekor', 'pack', 'bungkus', 'butir', 'lembar', 'potong', 'botol'];

    /** "GR" => "g", "PORSI (160 GR)" => "porsi", "L" => "l"; an unknown word is kept in lower case. */
    public static function normalize(?string $unit): ?string
    {
        if (! preg_match('/[A-Za-z]+/', (string) $unit, $m)) {
            return null;
        }
        $word = strtoupper($m[0]);

        return self::ALIASES[$word] ?? strtolower($word);
    }

    public static function isUnitWord(string $word): bool
    {
        return isset(self::ALIASES[strtoupper($word)]);
    }

    /**
     * How many $to make one $from, and whether that is an estimate (grams taken as millilitres). Null when the two
     * units do not convert.
     *
     * @return array{0: float, 1: bool}|null
     */
    public static function ratio(string $from, string $to): ?array
    {
        if ($from === $to) {
            return [1.0, false];
        }
        [$familyFrom, $sizeFrom] = self::SIZES[$from] ?? [null, null];
        [$familyTo, $sizeTo] = self::SIZES[$to] ?? [null, null];
        if ($familyFrom === null || $familyTo === null) {
            return null;
        }
        if ($familyFrom === $familyTo) {
            return [$sizeFrom / $sizeTo, false];
        }
        $weights = ['mass', 'volume'];
        if (in_array($familyFrom, $weights, true) && in_array($familyTo, $weights, true)) {
            return [$sizeFrom / $sizeTo, true];
        }

        return null;
    }

    /** Grams (or millilitres) in one unit; null for pieces and other units. */
    public static function grams(string $unit): ?float
    {
        [$family, $size] = self::SIZES[$unit] ?? [null, null];

        return in_array($family, ['mass', 'volume'], true) ? (float) $size : null;
    }

    /** Pieces and portions: a dish's food cost is per portion, so only a yield counted like this has one. */
    public static function counted(string $unit): bool
    {
        return (self::SIZES[$unit][0] ?? null) === 'each';
    }

    public static function label(?string $unit): string
    {
        return $unit === 'l' ? 'L' : (string) $unit;
    }

    /** 1.455 => "1,455"; 7500 => "7.500". */
    public static function number(float $value): string
    {
        $decimals = strlen(rtrim(substr(sprintf('%.4f', fmod(abs($value), 1)), 2), '0'));

        return number_format($value, $decimals, ',', '.');
    }
}
