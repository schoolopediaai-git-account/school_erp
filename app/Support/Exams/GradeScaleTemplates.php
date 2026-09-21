<?php

namespace App\Support\Exams;

/**
 * The grade scales a school can start from - read from
 * database/data/grade-scales.php, where each board's scheme is data, not code
 * (ADR-019). The school's board only decides the order of the list.
 */
final class GradeScaleTemplates
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $templates = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$templates ??= require database_path('data/grade-scales.php');
    }

    /** @return array<string, mixed>|null */
    public static function find(?string $key): ?array
    {
        return $key ? (self::all()[$key] ?? null) : null;
    }

    /**
     * The school's own board first, then those for any school, then other
     * boards'. Stable within each.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function ordered(?string $board): array
    {
        $templates = self::all();
        $rank = fn (array $t) => match (true) {
            $board !== null && in_array($board, $t['boards'], true) => 0,
            $t['boards'] === [] => 1,
            default => 2,
        };

        uasort($templates, fn (array $a, array $b) => $rank($a) <=> $rank($b));

        return $templates;
    }
}
