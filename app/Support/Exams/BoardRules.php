<?php

namespace App\Support\Exams;

use App\Support\Printing\TcFormats;

/**
 * What a board profile can say (M01-05, ADR-019) - the rules the result
 * engine and the Results screen read, never the board's name:
 *
 *   - `best_of`            the aggregate counts only the best N marked
 *                          subjects; null counts them all
 *   - `always_counted`     subject codes that are in the N whatever their
 *                          marks - English, where the board says so
 *   - `compartment_limit`  failing in up to this many subjects is a
 *                          compartment; filled into a new result, which can
 *                          change it
 *   - `min_attendance`     the attendance a student needs for a result;
 *                          filled into a new result the same way
 *   - `report_card_design` the design the board's results print in, when a
 *                          result does not choose one (M12-04)
 *   - `tc_format`          the transfer certificate layout the board
 *                          prescribes (Support\Printing\TcFormats); null is
 *                          the default layout (M14-02)
 *
 * normalise() is the gate, on the way in and the way out, so an old or
 * hand-edited row can only ever say something the engine understands.
 */
final class BoardRules
{
    public const MAX_BEST_OF = 15;

    /** @return array{best_of: ?int, always_counted: list<string>, compartment_limit: ?int, min_attendance: ?int, report_card_design: ?int, tc_format: ?string} */
    public static function empty(): array
    {
        return [
            'best_of' => null,
            'always_counted' => [],
            'compartment_limit' => null,
            'min_attendance' => null,
            'report_card_design' => null,
            'tc_format' => null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $rules
     * @return array{best_of: ?int, always_counted: list<string>, compartment_limit: ?int, min_attendance: ?int, report_card_design: ?int, tc_format: ?string}
     */
    public static function normalise(?array $rules): array
    {
        $r = (array) $rules;
        $int = function (mixed $v, int $min, int $max): ?int {
            if ($v === null || $v === '' || ! is_numeric($v)) {
                return null;
            }

            $n = (int) $v;

            return $n >= $min && $n <= $max ? $n : null;
        };

        $codes = collect((array) ($r['always_counted'] ?? []))
            ->filter(fn ($c) => is_string($c) && preg_match('/^[A-Za-z0-9_.\-]{1,20}$/', trim($c)))
            ->map(fn ($c) => strtoupper(trim($c)))
            ->unique()
            ->take(10)
            ->values()
            ->all();

        return [
            'best_of' => $int($r['best_of'] ?? null, 1, self::MAX_BEST_OF),
            'always_counted' => $codes,
            'compartment_limit' => $int($r['compartment_limit'] ?? null, 0, 10),
            'min_attendance' => $int($r['min_attendance'] ?? null, 1, 100),
            'report_card_design' => $int($r['report_card_design'] ?? null, 1, PHP_INT_MAX),
            // Only a layout the application has a template for.
            'tc_format' => is_string($r['tc_format'] ?? null) && array_key_exists($r['tc_format'], TcFormats::all()) ? $r['tc_format'] : null,
        ];
    }

    /**
     * Starting points a school can pick, from database/data/board-profiles.php.
     * Every number in them is **unverified** until checked against the
     * board's current circular (ADR-015); the screen says so.
     *
     * @return array<string, array{name: string, boards: list<string>, reference: string, rules: array<string, mixed>}>
     */
    public static function templates(?string $boardCode = null): array
    {
        $all = require database_path('data/board-profiles.php');

        // The school's own board first.
        uksort($all, fn ($a, $b) => [! in_array($boardCode, $all[$a]['boards'], true), $a] <=> [! in_array($boardCode, $all[$b]['boards'], true), $b]);

        return $all;
    }
}
