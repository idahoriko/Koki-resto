<?php

namespace App\Support;

/**
 * The look of guests' pages (QR menu and orders) for an outlet's brand. Obonk follows its printed e-menu
 * (public/brand/obonk); other brands use the KOKI colours until their own look is added.
 */
class BrandTheme
{
    public const DEFAULT = 'koki';

    public static function for(?string $brand): string
    {
        return str_contains(strtolower((string) $brand), 'obonk') ? 'obonk' : self::DEFAULT;
    }
}
