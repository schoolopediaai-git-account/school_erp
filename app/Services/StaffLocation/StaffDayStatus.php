<?php

namespace App\Services\StaffLocation;

use App\Models\StaffLocationSetting;
use App\Support\Attendance\AttendanceStatus as Status;
use Carbon\CarbonInterface;

/**
 * A location day's status from the school timings
 * (staff-location-attendance-plan.md §2 points 3 and 4):
 *
 *   in at or before start + grace             P
 *   after that, before Half day after         L (P when Mark Late is off)
 *   at or after Half day after                H
 *
 * and then Half day when the last out is before "Half day if check-out
 * before" (when set).
 */
class StaffDayStatus
{
    public static function forCheckIn(CarbonInterface $in, StaffLocationSetting $s): string
    {
        $onTime = $s->timeOn($in, $s->school_start_time)->addMinutes($s->grace_minutes);
        $halfDay = $s->timeOn($in, $s->half_day_after);

        if ($in->lessThanOrEqualTo($onTime)) {
            return Status::PRESENT;
        }

        if ($in->lessThan($halfDay)) {
            return $s->mark_late ? Status::LATE : Status::PRESENT;
        }

        return Status::HALF_DAY;
    }

    public static function afterCheckOut(string $status, ?CarbonInterface $out, StaffLocationSetting $s): string
    {
        if ($out === null || $s->half_day_if_checkout_before === null) {
            return $status;
        }

        if (! in_array($status, [Status::PRESENT, Status::LATE], true)) {
            return $status;
        }

        $before = $s->timeOn($out, $s->half_day_if_checkout_before);

        return $out->lessThan($before) ? Status::HALF_DAY : $status;
    }
}
