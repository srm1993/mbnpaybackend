<?php

namespace App\Support;

/**
 * All amounts inside MBNPAY are integer paise. Never use floats for balances.
 */
final class Money
{
    /** "100.50" | 100.5 | 100 -> 10050 paise. Rejects more than 2 decimals. */
    public static function toPaise(string|int|float $rupees): int
    {
        $s = is_string($rupees) ? trim($rupees) : sprintf('%.2f', $rupees);
        if (! preg_match('/^-?\d+(\.\d{1,2})?$/', $s)) {
            throw new \InvalidArgumentException("Invalid amount: {$s}");
        }
        $negative = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        [$whole, $frac] = array_pad(explode('.', $s, 2), 2, '0');
        $paise = ((int) $whole) * 100 + (int) str_pad($frac, 2, '0');
        return $negative ? -$paise : $paise;
    }

    public static function toRupees(int $paise): string
    {
        $neg = $paise < 0 ? '-' : '';
        $p = abs($paise);
        return $neg.intdiv($p, 100).'.'.str_pad((string) ($p % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Percentage of an amount with half-up rounding to the nearest paisa. $percent like 1.75 */
    public static function percentOf(int $paise, float $percent): int
    {
        // Work in micro-units to avoid float drift: percent scaled by 10^4.
        $scaled = (int) round($percent * 10000);
        $num = $paise * $scaled;                    // paise * percent * 10^4
        $den = 100 * 10000;
        $q = intdiv($num, $den);
        $r = $num % $den;
        if (abs($r) * 2 >= $den) {
            $q += $num >= 0 ? 1 : -1;
        }
        return $q;
    }
}
