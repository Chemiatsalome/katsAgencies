<?php

namespace App\Support;

/**
 * Exact decimal arithmetic for subscription financial calculations —
 * BCMath wrappers, never float. Every method takes and returns a decimal
 * STRING (matching Eloquent's own `decimal:2` cast, which already returns
 * a string, not a float, in this codebase).
 *
 * Intermediate calculations run at INTERNAL_SCALE (well beyond 2dp) so a
 * chain of multiply/divide operations (e.g. proration fractions) never
 * loses precision along the way — round() is applied exactly once, at the
 * final monetary result, never on an intermediate value.
 */
final class Money
{
    private const INTERNAL_SCALE = 8;

    private const MONEY_SCALE = 2;

    public static function add(string $a, string $b): string
    {
        return bcadd($a, $b, self::INTERNAL_SCALE);
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub($a, $b, self::INTERNAL_SCALE);
    }

    public static function mul(string $a, string $b): string
    {
        return bcmul($a, $b, self::INTERNAL_SCALE);
    }

    public static function div(string $a, string $b): string
    {
        if (bccomp($b, '0', self::INTERNAL_SCALE) === 0) {
            return '0';
        }

        return bcdiv($a, $b, self::INTERNAL_SCALE);
    }

    /** Round-half-up to 2dp — call this exactly once, on the final result only. */
    public static function round(string $value): string
    {
        $negative = bccomp($value, '0', self::INTERNAL_SCALE) < 0;
        $abs = $negative ? bcmul($value, '-1', self::INTERNAL_SCALE) : $value;

        $rounded = bcadd($abs, bcmul('5', bcpow('10', (string) (-self::MONEY_SCALE - 1), self::INTERNAL_SCALE), self::INTERNAL_SCALE), self::MONEY_SCALE);

        return $negative ? bcmul($rounded, '-1', self::MONEY_SCALE) : $rounded;
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp($a, $b, self::INTERNAL_SCALE);
    }

    public static function isZeroOrNegative(string $value): bool
    {
        return bccomp($value, '0', self::INTERNAL_SCALE) <= 0;
    }

    public static function max(string $a, string $b): string
    {
        return self::compare($a, $b) >= 0 ? $a : $b;
    }

    /** Clamp a value to never go below zero — used for "remaining" style results. */
    public static function floorAtZero(string $value): string
    {
        return self::max($value, '0');
    }
}
