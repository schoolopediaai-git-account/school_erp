<?php

namespace App\Support\Staff;

use App\Models\Staff;
use App\Models\User;

/**
 * The `photo_url` sent beside a staff member's name in the app (owner,
 * 2026-12-13): GET /api/v1/staff/{staff}/photo, or null.
 *
 * Every staff login may open any staff photograph - the staff app shows
 * them on leave, timetables, homework, notices and the registers, also to
 * somebody without the Staff page. A parent's login may not, so a parent
 * caller gets null rather than an address that would answer 403.
 *
 * Callers eager-load `photo` (or `staff.photo` through a user) so a list
 * costs one query, not one per row.
 */
final class StaffPhotoUrl
{
    /** Whether this login may read staff photographs: any staff (or system) role. */
    public static function canView(?User $viewer): bool
    {
        return in_array($viewer?->role?->scope, ['system', 'staff'], true);
    }

    public static function for(?Staff $staff, ?User $viewer): ?string
    {
        if (! $staff || ! self::canView($viewer) || $staff->photo === null) {
            return null;
        }

        return route('api.staff.photo', ['staff' => $staff->id]);
    }

    /** The photo of the staff record behind a login (a notice's sender, homework's teacher). */
    public static function forUser(?User $person, ?User $viewer): ?string
    {
        return $person ? self::for($person->staff, $viewer) : null;
    }
}
