<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Staff attendance by location (staff-location-attendance-contract.md 1).
 * A role the school has already edited on Settings -> Permissions no longer
 * follows the shipped defaults, so the new ticks are given here once:
 *
 * - My attendance (attendance.own) to every staff role, as the defaults do.
 * - Attendance by location settings to admin and principal.
 * - The In / out log (reports.attendance.location-log) to nobody.
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds
 * nothing twice.
 */
return new class extends Migration
{
    private const STAFF_ROLES = [
        'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department',
        'class_teacher', 'teacher', 'librarian', 'counsellor', 'lab_assistant',
        'accountant', 'clerk', 'receptionist', 'nurse', 'transport_incharge',
        'hostel_warden', 'security', 'support_staff', 'store_keeper', 'auditor',
    ];

    private const SETTINGS_ROLES = ['admin', 'principal'];

    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereIn('code', self::STAFF_ROLES)
            ->whereNotNull('abilities_configured_at')
            ->pluck('code', 'id');

        foreach ($roles as $roleId => $code) {
            $abilities = in_array($code, self::SETTINGS_ROLES, true)
                ? ['attendance.own', 'attendance.location-settings']
                : ['attendance.own'];

            foreach ($abilities as $ability) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId,
                    'ability' => $ability,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $abilities = ['attendance.location-settings', 'reports.attendance.location-log'];

        DB::table('role_abilities')->whereIn('ability', $abilities)->delete();
        DB::table('user_abilities')->whereIn('ability', $abilities)->delete();
    }
};
