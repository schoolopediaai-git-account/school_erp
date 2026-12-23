<?php

namespace App\Support\Exams;

/**
 * The grade scales a school can start from - read from
 * database/data/grade-scales.php, where every list of grades is data, not
 * code (ADR-019). Shown in the file's order; no board is named.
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
}
