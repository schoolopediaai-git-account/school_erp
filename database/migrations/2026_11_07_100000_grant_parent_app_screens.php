<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A parent's app screens become one tick each on Settings -> Permissions
 * (owner, 2026-11-07): Attendance, Fees, Timetable, Exams, Results, Library
 * books and Holidays. Until now they all rode on students.view.
 *
 * Nothing a parent sees changes on the day:
 *
 *  - a parent role still on the shipped defaults reads them from
 *    Support\Access\Abilities;
 *  - a parent role the school already edited is given them here - but only
 *    while it still holds students.view, since without it the school had
 *    already kept parents off their children's screens;
 *  - phones already signed in carry the abilities they were minted with, so
 *    the same seven are added to those tokens, or the next call would answer
 *    403 missing_ability until the parent signed in again.
 *
 * insertOrIgnore on the (role, ability) key, and a token that has one already
 * is not given it twice: running it again changes nothing.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ABILITIES = [
        'attendance.child',
        'fees.child',
        'timetable.child',
        'exams.child',
        'results.child',
        'library.child',
        'holidays.view',
    ];

    public function up(): void
    {
        $now = now();

        $parentRoles = DB::table('roles')->whereNull('deleted_at')->where('code', 'parent')->pluck('abilities_configured_at', 'id');

        foreach ($parentRoles as $roleId => $configuredAt) {
            $holdsStudents = DB::table('role_abilities')->where('role_id', $roleId)->where('ability', 'students.view')->exists();

            if ($configuredAt !== null && $holdsStudents) {
                foreach (self::ABILITIES as $ability) {
                    DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
                }
            }

            // The role as it now stands: defaults always hold students.view.
            if ($configuredAt !== null && ! $holdsStudents) {
                continue;
            }

            $userIds = DB::table('users')->where('role_id', $roleId)->pluck('id');

            DB::table('personal_access_tokens')
                ->where('tokenable_type', 'App\\Models\\User')
                ->whereIn('tokenable_id', $userIds)
                ->orderBy('id')
                ->each(function (object $token) {
                    $abilities = json_decode((string) $token->abilities, true) ?: [];

                    // A token that only says "*" can already do everything.
                    if (in_array('*', $abilities, true) || ! in_array('students.view', $abilities, true)) {
                        return;
                    }

                    $next = array_values(array_unique([...$abilities, ...self::ABILITIES]));

                    if ($next !== $abilities) {
                        DB::table('personal_access_tokens')->where('id', $token->id)->update(['abilities' => json_encode($next)]);
                    }
                });
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', self::ABILITIES)->delete();
        DB::table('user_abilities')->whereIn('ability', self::ABILITIES)->delete();
    }
};
