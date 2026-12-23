<?php

namespace App\Support\Attendance;

/**
 * The attendance codes, what each one means, and what it counts for.
 *
 * One place, because a percentage, an eligibility check and an absent alert
 * that each decided for themselves whether "late" is present would disagree
 * within a week. The weights are the school defaults recorded in
 * docs/rules/attendance.md until the attendance rules spec (M00-19) confirms
 * them against the board circular.
 */
final class AttendanceStatus
{
    public const PRESENT = 'P';

    public const ABSENT = 'A';

    public const LATE = 'L';

    public const HALF_DAY = 'H';

    public const LEAVE = 'LV';

    /**
     * Students only: preparation leave - the days off before a board exam to
     * study at home. The school gives them, so they count as days attended.
     */
    public const PREP_LEAVE = 'PL';

    /** Staff only: away on school work - an exam duty, a training. */
    public const ON_DUTY = 'OD';

    /** @return list<string> */
    public static function forStudents(): array
    {
        return [self::PRESENT, self::ABSENT, self::LATE, self::HALF_DAY, self::LEAVE, self::PREP_LEAVE];
    }

    /** @return list<string> */
    public static function forStaff(): array
    {
        return [self::PRESENT, self::ABSENT, self::LATE, self::HALF_DAY, self::LEAVE, self::ON_DUTY];
    }

    public static function label(string $code): string
    {
        return match ($code) {
            self::PRESENT => __('Present'),
            self::ABSENT => __('Absent'),
            self::LATE => __('Late'),
            self::HALF_DAY => __('Half day'),
            self::LEAVE => __('Leave'),
            self::PREP_LEAVE => __('Preparation leave'),
            self::ON_DUTY => __('On duty'),
            default => $code,
        };
    }

    /**
     * How much of a day the code is worth in a percentage. Late is a day
     * attended; half day is half; leave is a day not attended - approved, but
     * still not in class, which is what a 75% eligibility rule asks about.
     * Preparation leave is the school's own gift of days, so it counts in full.
     */
    public static function weight(string $code): float
    {
        return match ($code) {
            self::PRESENT, self::LATE, self::ON_DUTY, self::PREP_LEAVE => 1.0,
            self::HALF_DAY => 0.5,
            default => 0.0,
        };
    }

    /** Whether a parent should hear about it the same day (M05-08). */
    public static function isAbsence(string $code): bool
    {
        return $code === self::ABSENT;
    }

    /**
     * Token classes for a status chip. Colour never travels alone - the code
     * letter is always printed inside it.
     */
    public static function chipClasses(string $code): string
    {
        return match ($code) {
            self::PRESENT => 'bg-success-fill text-success border-success',
            self::ABSENT => 'bg-error-fill text-error border-error',
            self::LATE => 'bg-warning-fill text-warning border-warning',
            self::HALF_DAY => 'bg-amber-fill text-copper-text border-copper',
            self::LEAVE => 'bg-surface-sunk text-ink-soft border-line-strong',
            self::ON_DUTY => 'bg-surface-tint text-copper-text border-copper',
            self::PREP_LEAVE => 'bg-surface-tint text-success border-success',
            default => 'bg-surface-sunk text-ink-muted border-line',
        };
    }

    /**
     * A solid swatch for a day in a month strip - too small for a letter, so
     * the strip always sits beside the counts and a key that spell it out.
     */
    public static function dotClass(string $code): string
    {
        return match ($code) {
            self::PRESENT => 'bg-success',
            self::ABSENT => 'bg-error',
            self::LATE => 'bg-warning',
            self::HALF_DAY => 'bg-amber',
            self::LEAVE => 'bg-stone',
            self::ON_DUTY => 'bg-copper',
            self::PREP_LEAVE => 'bg-success/50',
            default => 'bg-line-strong',
        };
    }

    /** Below this a student is flagged - the usual board eligibility line. */
    public const THRESHOLD = 75;

    /** At or above this a day, a month or a person reads as good. */
    public const GOOD = 90;

    /**
     * Which band a percentage falls in: good (90 and up), fair (75 to 89),
     * poor (below 75), or null with nothing marked. One definition, so the
     * calendar, the year table and its chart shade alike.
     */
    public static function band(?float $percent): ?string
    {
        return match (true) {
            $percent === null => null,
            $percent >= self::GOOD => 'good',
            $percent >= self::THRESHOLD => 'fair',
            default => 'poor',
        };
    }

    /** Token classes for a cell shaded by band. The number is always printed in it. */
    public static function bandClasses(?float $percent): string
    {
        return match (self::band($percent)) {
            'good' => 'border-success/40 bg-success-fill text-success',
            'fair' => 'border-warning/40 bg-warning-fill text-warning',
            'poor' => 'border-error/40 bg-error-fill text-error',
            default => 'border-line bg-surface text-ink-muted',
        };
    }

    public static function isLow(?float $percent): bool
    {
        return $percent !== null && $percent < self::THRESHOLD;
    }

    /** Percentage of attended days, one decimal, or null with nothing to count. */
    public static function percent(float $attended, int $days): ?float
    {
        return $days > 0 ? round($attended / $days * 100, 1) : null;
    }
}
