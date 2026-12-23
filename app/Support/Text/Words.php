<?php

namespace App\Support\Text;

use Carbon\CarbonInterface;

/**
 * Numbers and dates in English words, the way Indian certificates write them.
 *
 * A transfer certificate carries the date of birth and the class twice - in
 * figures and in words - because a figure is easy to alter and a sentence is
 * not. "26/06/2012" becomes "Twenty Sixth June Two Thousand Twelve"; class
 * "VIII" becomes "Eighth".
 *
 * Whole numbers use the Indian system (crore, lakh, thousand), so the same
 * helper says a fee receipt's rupees (Support\Fees\Money::words). Years are
 * said the same way - "Two Thousand Twelve" - which is how the certificates
 * this replaces were written.
 */
final class Words
{
    private const ONES = [
        '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen',
        'Eighteen', 'Nineteen',
    ];

    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    /** The last word of a cardinal, turned into its ordinal. */
    private const ORDINAL_ENDINGS = [
        'One' => 'First', 'Two' => 'Second', 'Three' => 'Third', 'Four' => 'Fourth',
        'Five' => 'Fifth', 'Six' => 'Sixth', 'Seven' => 'Seventh', 'Eight' => 'Eighth',
        'Nine' => 'Ninth', 'Ten' => 'Tenth', 'Eleven' => 'Eleventh', 'Twelve' => 'Twelfth',
        'Thirteen' => 'Thirteenth', 'Fourteen' => 'Fourteenth', 'Fifteen' => 'Fifteenth',
        'Sixteen' => 'Sixteenth', 'Seventeen' => 'Seventeenth', 'Eighteen' => 'Eighteenth',
        'Nineteen' => 'Nineteenth', 'Twenty' => 'Twentieth', 'Thirty' => 'Thirtieth',
        'Forty' => 'Fortieth', 'Fifty' => 'Fiftieth', 'Sixty' => 'Sixtieth',
        'Seventy' => 'Seventieth', 'Eighty' => 'Eightieth', 'Ninety' => 'Ninetieth',
        'Hundred' => 'Hundredth', 'Thousand' => 'Thousandth',
    ];

    private const ROMAN = ['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90,
        'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1];

    /** 2012 -> "Two Thousand Twelve"; 125000 -> "One Lakh Twenty Five Thousand". */
    public static function cardinal(int $n): string
    {
        if ($n === 0) {
            return 'Zero';
        }

        if ($n < 0) {
            return 'Minus '.self::cardinal(-$n);
        }

        $parts = [];

        // Crore, lakh, thousand, then the last three digits.
        foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand'] as $unit => $name) {
            if ($n >= $unit) {
                $parts[] = self::under1000(intdiv($n, $unit)).' '.$name;
                $n %= $unit;
            }
        }

        if ($n > 0) {
            $parts[] = self::under1000($n);
        }

        return implode(' ', $parts);
    }

    /** 8 -> "Eighth"; 21 -> "Twenty First"; 100 -> "One Hundredth". */
    public static function ordinal(int $n): string
    {
        $said = self::cardinal($n);
        $words = explode(' ', $said);
        $last = array_pop($words);
        $words[] = self::ORDINAL_ENDINGS[$last] ?? $last.'th';

        return implode(' ', $words);
    }

    /** 26 June 2012 -> "Twenty Sixth June Two Thousand Twelve". */
    public static function date(CarbonInterface $date): string
    {
        return self::ordinal((int) $date->format('j')).' '.$date->format('F').' '.self::cardinal((int) $date->format('Y'));
    }

    /**
     * A class as a number, when its code is one: "VIII" or "8" -> 8. Null for
     * a class that is not counted - Nursery, LKG, "Prep".
     */
    public static function classNumber(string $code): ?int
    {
        $code = strtoupper(trim($code));

        if ($code === '') {
            return null;
        }

        if (ctype_digit($code)) {
            $n = (int) $code;

            return $n >= 1 && $n <= 12 ? $n : null;
        }

        if (preg_match('/^[IVX]+$/', $code) !== 1) {
            return null;
        }

        $n = 0;
        $rest = $code;

        foreach (self::ROMAN as $symbol => $value) {
            while (str_starts_with($rest, $symbol)) {
                $n += $value;
                $rest = substr($rest, strlen($symbol));
            }
        }

        // "IIII" parses to 4 but is not how anybody writes a class; only the
        // canonical spelling counts, so a typo is not read as a class.
        return $rest === '' && $n >= 1 && $n <= 12 && self::roman($n) === $code ? $n : null;
    }

    /** 8 -> "VIII". */
    public static function roman(int $n): string
    {
        $said = '';

        foreach (self::ROMAN as $symbol => $value) {
            while ($n >= $value) {
                $said .= $symbol;
                $n -= $value;
            }
        }

        return $said;
    }

    private static function under1000(int $n): string
    {
        $said = '';

        if ($n >= 100) {
            $said = self::ONES[intdiv($n, 100)].' Hundred';
            $n %= 100;
        }

        return trim($said.' '.self::under100($n));
    }

    private static function under100(int $n): string
    {
        if ($n < 20) {
            return self::ONES[$n];
        }

        return trim(self::TENS[intdiv($n, 10)].' '.self::ONES[$n % 10]);
    }
}
