<?php

namespace App\Support\Lookups;

/**
 * How a typed district name is compared with the list.
 *
 * Districts were free text for years, so the register holds "South 24 PGNS.",
 * "24 Pgs (S)" and "S. 24 Parganas" for one place. key() turns each spelling
 * into the same comparison string - lower case, no spaces or punctuation, the
 * usual abbreviations written out - so matching is a plain string compare.
 *
 * Pure and dependency-free on purpose: the migration that backfills the old
 * text uses it as well as DistrictService, and both must decide alike.
 */
final class DistrictName
{
    /** Short forms clerks type, by whole word, after lower-casing. */
    private const WORDS = [
        'pgns' => 'parganas', 'pgn' => 'parganas', 'pgs' => 'parganas', 'pg' => 'parganas',
        'pargana' => 'parganas', 'parganah' => 'parganas',
        'dist' => '', 'distt' => '', 'district' => '',
    ];

    /** A single letter in front of, or after, the name: the compass point. */
    private const POINTS = ['s' => 'south', 'n' => 'north', 'e' => 'east', 'w' => 'west'];

    /** The name as the list writes it, with spaces tidied: what a new row stores. */
    public static function clean(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    /**
     * The comparison string. Empty when nothing usable was typed.
     */
    public static function key(?string $text): string
    {
        $text = mb_strtolower(self::clean($text));

        // Punctuation separates words ("24 pgs.(s)" is four of them).
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $words = array_values(array_filter(
            array_map(fn (string $w) => self::WORDS[$w] ?? $w, $words),
            fn (string $w) => $w !== '',
        ));

        // "24 parganas s" -> "s 24 parganas": a trailing point goes in front.
        $last = count($words) - 1;

        if ($last > 0 && isset(self::POINTS[$words[$last]])) {
            array_unshift($words, array_pop($words));
        }

        if (count($words) > 1 && isset(self::POINTS[$words[0]])) {
            $words[0] = self::POINTS[$words[0]];
        }

        return implode('', $words);
    }
}
