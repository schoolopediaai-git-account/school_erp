<?php

namespace App\Support\Exams;

/**
 * The marks distribution patterns a school can start from - read from
 * database/data/mark-patterns.php, where each board's scheme is data, not code
 * (ADR-019).
 *
 * The school's board and the class being set only decide the order of the
 * list, and which pattern is shown as "suggested". Nothing here or downstream
 * branches on a board's name.
 */
final class MarkPatterns
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $patterns = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$patterns ??= require database_path('data/mark-patterns.php');
    }

    /** @return array<string, mixed>|null */
    public static function find(?string $key): ?array
    {
        return $key ? (self::all()[$key] ?? null) : null;
    }

    /**
     * Every pattern, most fitting first: the school's own board before those
     * for any school before other boards', and within each, the ones made for
     * this class first. `suggested` is true for one made for this class that
     * is not another board's.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function ordered(?string $board, ?string $classCode = null): array
    {
        $scored = [];

        foreach (self::all() as $key => $pattern) {
            $boardRank = match (true) {
                $board !== null && in_array($board, $pattern['boards'], true) => 0,
                $pattern['boards'] === [] => 1,
                default => 2,
            };

            $forClass = $classCode !== null && in_array($classCode, $pattern['classes'] ?? [], true);

            $scored[$key] = $pattern + [
                'rank' => $boardRank * 2 + ($forClass ? 0 : 1),
                'suggested' => $forClass && $boardRank < 2,
            ];
        }

        // Stable: equal ranks keep the data file's order.
        uasort($scored, fn (array $a, array $b) => $a['rank'] <=> $b['rank']);

        return $scored;
    }

    /**
     * key => name, in the same order.
     *
     * @return array<string, string>
     */
    public static function options(?string $board, ?string $classCode = null): array
    {
        return array_map(fn (array $pattern) => __($pattern['name']), self::ordered($board, $classCode));
    }
}
