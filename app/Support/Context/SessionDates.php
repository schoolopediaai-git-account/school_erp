<?php

namespace App\Support\Context;

use App\Models\AcademicSession;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Days inside an academic session. Every date a screen fills in by itself -
 * an admission date, a homework's day, the day an attendance register opens
 * on - is today while today is inside the session picked in the top bar, and
 * the session's last day once it is over (or its first day before it has
 * begun). Owner rule, 2026-12-06: everything follows the picked session.
 */
final class SessionDates
{
    /**
     * Today, kept inside the session: never after its last day, never before
     * its first. Without a session (or without dates), simply today.
     */
    public static function defaultDay(?AcademicSession $session = null, ?CarbonInterface $today = null): CarbonImmutable
    {
        $session ??= app(SchoolContext::class)->session();
        $day = CarbonImmutable::parse($today ?? CarbonImmutable::today())->startOfDay();

        return self::clamp($day, $session);
    }

    /** A day pulled inside the session's first and last day. */
    public static function clamp(CarbonInterface $day, ?AcademicSession $session): CarbonImmutable
    {
        $day = CarbonImmutable::parse($day)->startOfDay();

        if ($session === null) {
            return $day;
        }

        if ($session->ends_on !== null && $day->gt($session->ends_on)) {
            $day = CarbonImmutable::parse($session->ends_on)->startOfDay();
        }

        if ($session->starts_on !== null && $day->lt($session->starts_on)) {
            $day = CarbonImmutable::parse($session->starts_on)->startOfDay();
        }

        return $day;
    }

    /** Whether a Y-m-d day falls inside the session (a session without dates holds every day). */
    public static function contains(?AcademicSession $session, string $day): bool
    {
        if ($session === null) {
            return true;
        }

        if ($session->starts_on !== null && $day < $session->starts_on->toDateString()) {
            return false;
        }

        return ! ($session->ends_on !== null && $day > $session->ends_on->toDateString());
    }
}
