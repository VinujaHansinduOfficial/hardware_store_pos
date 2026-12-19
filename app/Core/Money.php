<?php
namespace App\Core;

/**
 * Exact integer-cent monetary arithmetic (avoids IEEE-754 floating-point drift).
 */
class Money
{
    public static function toCents(float|int|string $amount): int
    {
        return (int)round(((float)$amount) * 100, 0, PHP_ROUND_HALF_UP);
    }

    public static function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }

    public static function formatDecimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    public static function add(int $aCents, int $bCents): int
    {
        return $aCents + $bCents;
    }

    public static function sub(int $aCents, int $bCents): int
    {
        return $aCents - $bCents;
    }

    public static function mulQty(int $unitCents, float $qty): int
    {
        return (int)round($unitCents * $qty, 0, PHP_ROUND_HALF_UP);
    }

    public static function applyPercent(int $baseCents, float $percent): int
    {
        return (int)round($baseCents * ($percent / 100.0), 0, PHP_ROUND_HALF_UP);
    }
}
