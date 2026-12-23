<?php

namespace App\Support\Context;

use App\Models\AcademicSession;
use Carbon\CarbonImmutable;

/**
 * The default day a page opens on, inside the session picked in the top bar
 * (owner, 2026-12-06: every list, report and default follows that session).
 *
 *   - today, when today falls inside the session;
 *   - the session's last day, when the session is over (last year picked);
 *   - the session's first day, when it has not started yet (next year set up
 *     early) - its last day would be months ahead of anything recorded.
 *
 * With no session at all, plain today. Dates are Y-m-d on the app clock (IST).
 */
final class SessionDay
{
    public static function today(?AcademicSession $session = null): CarbonImmutable
    {
        $session ??= app(SchoolContext::class)->session();
        $today = CarbonImmutable::today();

        if ($session === null || $session->starts_on === null || $session->ends_on === null) {
            return $today;
        }

        $starts = CarbonImmutable::parse($session->starts_on->toDateString());
        $ends = CarbonImmutable::parse($session->ends_on->toDateString());

        return match (true) {
            $today->greaterThan($ends) => $ends,
            $today->lessThan($starts) => $starts,
            default => $today,
        };
    }

    /** today() as Y-m-d. */
    public static function date(?AcademicSession $session = null): string
    {
        return self::today($session)->toDateString();
    }

    /**
     * The first of today()'s month, never before the session's first day -
     * the "this month so far" default.
     */
    public static function monthStart(?AcademicSession $session = null): string
    {
        $session ??= app(SchoolContext::class)->session();
        $first = self::today($session)->startOfMonth();

        if ($session?->starts_on !== null) {
            $starts = CarbonImmutable::parse($session->starts_on->toDateString());

            if ($first->lessThan($starts)) {
                return $starts->toDateString();
            }
        }

        return $first->toDateString();
    }
}
