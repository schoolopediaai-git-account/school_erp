<?php

namespace App\Support\Payroll;

use InvalidArgumentException;

/**
 * Payroll arithmetic, in strings with bcmath - never floats (payroll design
 * §16). A float that is a paisa off on one payslip is a paisa off on the
 * PF return, and nobody can say why.
 *
 * Intermediate figures carry SCALE decimals; an amount is rounded to the
 * whole rupee once, where it is recorded (round(): half up; ceil(): up, for
 * ESI). Results come back as plain decimal strings ("1800.00" from money()).
 */
final class Rupees
{
    /** Decimals carried through intermediate steps. */
    public const SCALE = 6;

    /** A number as a bcmath operand: null and '' are zero; anything else must be numeric. */
    public static function of(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            // Only reached from a careless caller; written out exactly, not in exponent form.
            return rtrim(rtrim(number_format($value, self::SCALE, '.', ''), '0'), '.') ?: '0';
        }

        $value = trim((string) $value);

        if (! is_numeric($value) || stripos($value, 'e') !== false) {
            throw new InvalidArgumentException("Not an amount: [{$value}]");
        }

        return $value;
    }

    public static function add(mixed ...$values): string
    {
        $sum = '0';

        foreach ($values as $value) {
            $sum = bcadd($sum, self::of($value), self::SCALE);
        }

        return $sum;
    }

    public static function sub(mixed $a, mixed $b): string
    {
        return bcsub(self::of($a), self::of($b), self::SCALE);
    }

    public static function mul(mixed $a, mixed $b): string
    {
        return bcmul(self::of($a), self::of($b), self::SCALE);
    }

    public static function div(mixed $a, mixed $b): string
    {
        $b = self::of($b);

        if (bccomp($b, '0', self::SCALE) === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }

        return bcdiv(self::of($a), $b, self::SCALE);
    }

    /** $pct percent of $base. */
    public static function percent(mixed $base, mixed $pct): string
    {
        return bcdiv(bcmul(self::of($base), self::of($pct), self::SCALE + 2), '100', self::SCALE);
    }

    /** -1, 0 or 1. */
    public static function cmp(mixed $a, mixed $b): int
    {
        return bccomp(self::of($a), self::of($b), self::SCALE);
    }

    public static function isZero(mixed $a): bool
    {
        return self::cmp($a, '0') === 0;
    }

    public static function min(mixed $a, mixed $b): string
    {
        return self::cmp($a, $b) <= 0 ? self::of($a) : self::of($b);
    }

    public static function max(mixed $a, mixed $b): string
    {
        return self::cmp($a, $b) >= 0 ? self::of($a) : self::of($b);
    }

    /** Half up to the whole rupee ("1234.50" -> "1235.00"); half away from zero below it. */
    public static function round(mixed $a): string
    {
        $a = self::of($a);
        $negative = bccomp($a, '0', self::SCALE) < 0;
        $abs = $negative ? bcmul($a, '-1', self::SCALE) : $a;
        // bcadd at scale 0 truncates, which for a positive number is floor.
        $rounded = bcadd($abs, '0.5', 0);

        return self::money($negative && $rounded !== '0' ? '-'.$rounded : $rounded);
    }

    /** Up to the whole rupee ("12.01" -> "13.00") - ESI is rounded up by law. */
    public static function ceil(mixed $a): string
    {
        $a = self::of($a);
        $truncated = bcadd($a, '0', 0);

        if (bccomp($a, '0', self::SCALE) > 0 && bccomp($a, $truncated, self::SCALE) > 0) {
            $truncated = bcadd($truncated, '1', 0);
        }

        return self::money($truncated);
    }

    /** Two decimals, as a decimal(12,2) column holds it. Truncates beyond the paisa; round first. */
    public static function money(mixed $a): string
    {
        $value = bcadd(self::of($a), '0', 2);

        return $value === '-0.00' ? '0.00' : $value;
    }
}
