<?php

namespace App\Services\Chatbot\Query;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * The values of a query's named parameters, from the slots Claude (or a
 * saved query's pattern) read out of the question - worked out on the app's
 * own clock, Asia/Kolkata, so "today" is the school's today.
 *
 * Relative slots stay relative ("yesterday", "this_month"): a saved query run
 * tomorrow reads tomorrow.
 */
final class QueryParams
{
    /**
     * date: 'today' | 'yesterday' | 'YYYY-MM-DD'; month: 'this_month' |
     * 'last_month' | 'YYYY-MM'.
     *
     * @param  array{class_id?: ?int, section_id?: ?int, date?: ?string, month?: ?string, from?: ?string, to?: ?string, gender?: ?string, number?: int|float|null}  $slots
     * @return array<string, mixed> param => value, from the IST app clock (:today always set)
     */
    public static function resolve(array $slots): array
    {
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $out = ['today' => $today->toDateString()];

        foreach (['class_id', 'section_id'] as $key) {
            if (isset($slots[$key]) && is_numeric($slots[$key]) && (int) $slots[$key] > 0) {
                $out[$key] = (int) $slots[$key];
            }
        }

        foreach (['date', 'from', 'to'] as $key) {
            $day = self::day($slots[$key] ?? null, $today);

            if ($day !== null) {
                $out[$key] = $day;
            }
        }

        $month = self::month($slots['month'] ?? null, $today);

        if ($month !== null) {
            $out['month_start'] = $month->startOfMonth()->toDateString();
            $out['month_end'] = $month->endOfMonth()->toDateString();
        }

        $gender = self::gender($slots['gender'] ?? null);

        if ($gender !== null) {
            $out['gender'] = $gender;
        }

        if (isset($slots['number']) && is_numeric($slots['number'])) {
            $number = $slots['number'];
            $out['number'] = is_string($number) ? (str_contains($number, '.') ? (float) $number : (int) $number) : $number;
        }

        return $out;
    }

    private static function day(mixed $value, CarbonImmutable $today): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = strtolower(trim($value));

        return match (true) {
            $value === 'today' => $today->toDateString(),
            $value === 'yesterday' => $today->subDay()->toDateString(),
            $value === 'tomorrow' => $today->addDay()->toDateString(),
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 => self::valid($value, 'Y-m-d')?->toDateString(),
            default => null,
        };
    }

    private static function month(mixed $value, CarbonImmutable $today): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = strtolower(trim($value));

        return match (true) {
            $value === 'this_month' => $today->startOfMonth(),
            $value === 'last_month' => $today->startOfMonth()->subMonth(),
            preg_match('/^\d{4}-\d{2}$/', $value) === 1 => self::valid($value.'-01', 'Y-m-d'),
            default => null,
        };
    }

    /** The gender list's codes (M, F, O); "girls", "female"... read as theirs. */
    private static function gender(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return match (strtolower(trim($value))) {
            'm', 'male', 'boy', 'boys' => 'M',
            'f', 'female', 'girl', 'girls' => 'F',
            'o', 'other' => 'O',
            default => null,
        };
    }

    private static function valid(string $value, string $format): ?CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('!'.$format, $value, config('app.timezone'));
        } catch (Throwable) {
            return null;
        }

        return $date !== false && $date->format($format) === $value ? $date : null;
    }
}
