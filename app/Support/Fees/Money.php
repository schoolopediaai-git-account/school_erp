<?php

namespace App\Support\Fees;

use App\Support\Text\Words;

/**
 * How money is rounded and written down (M08-06).
 *
 * One helper, used everywhere, for the reason section 5.4 of the design gives:
 * a second copy of a rounding rule agrees with the first right up to the day it
 * does not, and the day it does not is a parent on the phone.
 *
 * Rounding is **half up, to the rupee, once** - at the point a figure is
 * recorded, never part-way through a calculation. Intermediate arithmetic stays
 * in paise.
 */
class Money
{
    /** Half up to the rupee. The one rounding rule in the module. */
    public static function round(float $amount): float
    {
        return round($amount, 0, PHP_ROUND_HALF_UP);
    }

    /** Keep paise, but kill the floating-point dust. */
    public static function paise(float $amount): float
    {
        return round($amount, 2);
    }

    /** The largest single fee any form will take: ₹99,99,999.99. */
    public const MAX_FEE = 9999999.99;

    /**
     * An amount as somebody typed it - "12,000", "₹12000", " 12000.50 " -
     * read in paise, or null when it is not a number at all. Range checks are
     * the caller's, because the message names what the amount is for.
     */
    public static function parse(mixed $typed): ?float
    {
        if (is_string($typed)) {
            $typed = str_replace([',', '₹', ' '], '', trim($typed));
        }

        if (! is_numeric($typed)) {
            return null;
        }

        return self::paise((float) $typed);
    }

    /** Are these the same amount, allowing for float noise? */
    public static function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.005;
    }

    public static function isZero(float $amount): bool
    {
        return abs($amount) < 0.005;
    }

    /**
     * Split an amount into n whole-paise shares, the remainder on the first.
     *
     * Question 13 of the rules the accountant signs. Written here so it is
     * testable and in one place - not so it is settled.
     *
     * @return array<int, float> 1-based: seq => share
     */
    public static function split(float $amount, int $parts): array
    {
        $paise = (int) round($amount * 100);
        $each = intdiv($paise, $parts);
        $remainder = $paise - ($each * $parts);

        $shares = [];

        for ($seq = 1; $seq <= $parts; $seq++) {
            $shares[$seq] = ($each + ($seq === 1 ? $remainder : 0)) / 100;
        }

        return $shares;
    }

    /** "₹11,374.00" - the Indian grouping, because the reader is Indian. */
    public static function rupees(float $amount, bool $paise = true): string
    {
        $formatted = self::group(abs($amount), $paise);

        return ($amount < 0 ? '−₹' : '₹').$formatted;
    }

    /**
     * "₹18.4 lakh", "₹1.2 crore", "₹45,600" - a headline figure short enough
     * for a dashboard tile. Below a lakh the whole rupees are shown.
     */
    public static function compact(float $amount): string
    {
        $sign = $amount < 0 ? '−₹' : '₹';
        $abs = abs($amount);

        return match (true) {
            $abs >= 10000000 => $sign.rtrim(rtrim(number_format($abs / 10000000, 2, '.', ''), '0'), '.').' crore',
            $abs >= 100000 => $sign.rtrim(rtrim(number_format($abs / 100000, 1, '.', ''), '0'), '.').' lakh',
            default => $sign.self::group($abs, false),
        };
    }

    /**
     * "Rupees Eleven Thousand Three Hundred Seventy Four and Fifty Paise only".
     *
     * Every receipt in the country carries the amount in words, and it is the
     * line a parent checks when the figure is disputed. Written in the Indian
     * system - crore, lakh, thousand - because "eleven million" on a school
     * receipt in Kota means nothing to anybody.
     */
    public static function words(float $amount): string
    {
        $whole = (int) floor(abs($amount));
        $paise = (int) round((abs($amount) - $whole) * 100);

        $said = 'Rupees '.self::say($whole);

        if ($paise > 0) {
            $said .= ' and '.self::say($paise).' Paise';
        }

        return $said.' only';
    }

    /** A whole number in the Indian system - the same words a TC uses (Support\Text\Words). */
    private static function say(int $n): string
    {
        return Words::cardinal($n);
    }

    /** 1234567.5 → "12,34,567.50" - lakhs and crores, not thousands. */
    public static function group(float $amount, bool $paise = true): string
    {
        $fixed = number_format($amount, $paise ? 2 : 0, '.', '');
        [$whole, $fraction] = array_pad(explode('.', $fixed), 2, null);

        $last3 = substr($whole, -3);
        $rest = substr($whole, 0, -3);

        if ($rest !== '' && $rest !== false) {
            // Every two digits from here up: 12,34,567 rather than 1,234,567.
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $last3 = $rest.','.$last3;
        }

        return $fraction === null ? $last3 : $last3.'.'.$fraction;
    }
}
