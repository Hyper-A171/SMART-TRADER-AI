<?php

namespace App\Services\Trading;

/**
 * Decimal-safe financial arithmetic helper built on BCMath to avoid floating-point drift.
 */
final class DecimalMath
{
    private const INTERNAL_SCALE = 8;

    public static function add(float|int|string $a, float|int|string $b, int $scale = 4): float
    {
        return self::round(bcadd(self::str($a), self::str($b), self::INTERNAL_SCALE), $scale);
    }

    public static function sub(float|int|string $a, float|int|string $b, int $scale = 4): float
    {
        return self::round(bcsub(self::str($a), self::str($b), self::INTERNAL_SCALE), $scale);
    }

    public static function mul(float|int|string $a, float|int|string $b, int $scale = 4): float
    {
        return self::round(bcmul(self::str($a), self::str($b), self::INTERNAL_SCALE), $scale);
    }

    public static function div(float|int|string $a, float|int|string $b, int $scale = 4): float
    {
        $divisor = self::str($b);
        if (bccomp($divisor, '0', self::INTERNAL_SCALE) === 0) {
            return 0.0;
        }

        return self::round(bcdiv(self::str($a), $divisor, self::INTERNAL_SCALE), $scale);
    }

    public static function round(float|int|string $value, int $scale = 4): float
    {
        return round((float) $value, $scale);
    }

    private static function str(float|int|string $value): string
    {
        return number_format((float) $value, self::INTERNAL_SCALE, '.', '');
    }
}
