<?php

namespace App\Support\Html;

/**
 * Takes the indentation off rendered HTML (R-9, PROJECT_PLAN 8.2).
 *
 * Only the whitespace at the start of a line goes, and runs of blank lines
 * become one. Newlines stay, so nothing that reads line by line changes: a
 * `//` comment in an Alpine expression still ends at its newline, and text
 * still has a space where it had a line break. The page renders exactly as it
 * did - HTML collapses whitespace anyway - except inside `<textarea>`,
 * `<pre>` and `<script>`, where spacing is the content; those are left as
 * they are.
 */
final class Indentation
{
    public static function strip(string $html): string
    {
        $kept = [];

        // Set aside what must not be touched.
        $html = preg_replace_callback(
            '#<(textarea|pre|script)\b[^>]*>.*?</\1>#is',
            function (array $m) use (&$kept) {
                $kept[] = $m[0];

                return "\x1A".(count($kept) - 1)."\x1A";
            },
            $html,
        ) ?? $html;

        $html = preg_replace(["/\n[ \t]+/", "/\n{2,}/"], ["\n", "\n"], $html) ?? $html;

        return preg_replace_callback("/\x1A(\\d+)\x1A/", fn (array $m) => $kept[(int) $m[1]], $html) ?? $html;
    }
}
