<?php

namespace App\Support\Privacy;

/**
 * Identity numbers shown at a glance show only their last few characters.
 *
 * A quick-view panel slides over a list on a shared office screen, so the full
 * Aadhaar or PAN has no business being in it (DPDP, §8.9). The full number
 * stays on the record's own form, behind a deliberate click. UIDAI's own
 * "masked Aadhaar" shows the last four digits, and so does this.
 */
final class Mask
{
    /** "XXXX XXXX 1234", or null. */
    public static function aadhaar(?string $number): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $number);

        return strlen($digits) >= 4 ? 'XXXX XXXX '.substr($digits, -4) : null;
    }

    /** "XXXXX1234F" - the four digits and the check letter, or null. */
    public static function pan(?string $pan): ?string
    {
        $pan = strtoupper(trim((string) $pan));

        return strlen($pan) === 10 ? 'XXXXX'.substr($pan, 5) : null;
    }

    /** A bank account number as "XXXXXX1234" - the last four only - or null. */
    public static function account(?string $number): ?string
    {
        $number = preg_replace('/\s+/', '', (string) $number);

        return strlen($number) >= 4 ? 'XXXXXX'.substr($number, -4) : null;
    }
}
