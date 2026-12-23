<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every kind Reports -> Students · class-wise can split the roll by, in the
 * order the Report dropdown lists them. A kind whose class is not there
 * (yet) is simply left out, so the page never breaks over a missing one.
 */
final class Breakdowns
{
    public const DEFAULT = 'details';

    /** @var array<string, class-string<Breakdown>> */
    public const KINDS = [
        'details' => DetailsBreakdown::class,
        'attendance' => AttendanceBreakdown::class,
        'result' => ResultBreakdown::class,
        'subject' => SubjectMarksBreakdown::class,
        'fees' => FeeBreakdown::class,
        'library' => LibraryBreakdown::class,
    ];

    /** @return array<string, Breakdown> key => kind, in dropdown order */
    public static function all(): array
    {
        $kinds = [];

        foreach (self::KINDS as $key => $class) {
            if (class_exists($class)) {
                $kinds[$key] = app($class);
            }
        }

        return $kinds;
    }

    public static function get(string $key): ?Breakdown
    {
        $class = self::KINDS[$key] ?? null;

        return $class !== null && class_exists($class) ? app($class) : null;
    }

    /**
     * The kind's filters as the page may use them: each one the kind declares,
     * its default when missing or not allowed - a select must be one of its
     * options, a date a real Y-m-d. Anything else in the URL is dropped.
     *
     * @param  array<mixed>  $filters
     * @return array<string, string|null>
     */
    public static function clean(Breakdown $kind, array $filters): array
    {
        $defaults = $kind->defaults();
        $clean = [];

        foreach ($kind->filters() as $name => $filter) {
            $given = $filters[$name] ?? null;
            $given = is_scalar($given) ? trim((string) $given) : null;

            $ok = match ($filter['type']) {
                'select' => $given !== null && $given !== '' && array_key_exists($given, $filter['options'] ?? []),
                'date' => $given !== null && self::isDate($given),
                default => false,
            };

            $clean[$name] = $ok ? $given : ($defaults[$name] ?? null);
        }

        return $clean;
    }

    /**
     * The kind's values as the table's columns, plus any key the counts hold
     * that it does not name (a count never vanishes), the muted ones last.
     * The web page and the app's report both lay the table out with this.
     *
     * @param  array<string, string|null>  $filters
     * @param  array<int, array<string, int>>  $counts
     * @return array<string, string>
     */
    public static function columns(Breakdown $kind, array $filters, array $counts): array
    {
        $values = $kind->values($filters);

        foreach ($counts as $byValue) {
            foreach (array_keys($byValue) as $key) {
                $values[(string) $key] ??= __('Other');
            }
        }

        $muted = array_intersect_key($values, array_flip($kind->mutedValues()));

        return array_diff_key($values, $muted) + $muted;
    }

    /**
     * What the counts are of, for titles and the crumb: the report and its
     * chosen filters - "Attendance, 01/04/2026 – 31/10/2026",
     * "Student details, Gender".
     *
     * @param  array<string, string|null>  $filters
     */
    public static function describe(Breakdown $kind, array $filters): string
    {
        $parts = [];
        $dates = [];

        foreach ($kind->filters() as $name => $filter) {
            $given = $filters[$name] ?? null;

            if ($given === null || $given === '') {
                continue;
            }

            if ($filter['type'] === 'date') {
                $dates[] = CarbonImmutable::parse($given)->format('d/m/Y');

                continue;
            }

            $parts[] = $filter['options'][$given] ?? $given;
        }

        if ($dates !== []) {
            $parts[] = implode(' – ', $dates);
        }

        return implode(', ', array_merge([$kind->label()], $parts));
    }

    public static function isDate(string $value): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== null && $date->format('Y-m-d') === $value;
    }

    /**
     * The order every kind lists its students in: class, section, roll no
     * (2 before 10), then name - as Incomplete data lists them.
     *
     * @param  Builder<Student>  $query  a roll query (students joined to enrollments)
     * @return Builder<Student>
     */
    public static function inListOrder(Builder $query): Builder
    {
        return $query
            ->select('students.*')
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo'])
            ->orderBy('enrollments.school_class_id')
            ->orderBy('enrollments.section_id')
            ->orderByRaw('enrollments.roll_no IS NULL, LENGTH(enrollments.roll_no), enrollments.roll_no')
            ->orderBy('students.first_name')
            ->orderBy('students.last_name');
    }
}
