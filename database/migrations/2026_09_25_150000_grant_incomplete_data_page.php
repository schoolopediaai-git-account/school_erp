<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Students -> Incomplete data (students.incomplete) is a new page. A role the
 * school has already edited on Settings -> Permissions no longer follows the
 * shipped defaults, so without this nobody but super admin would see it
 * until somebody ticked it. The roles the defaults give it to are given it
 * once, here - View for all of them, Edit for admin and principal, as every
 * other page starts (Abilities::defaults).
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds
 * nothing twice. A role that has not been edited reads the defaults and
 * needs no row.
 */
return new class extends Migration
{
    private const ROLES = [
        'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department',
        'class_teacher', 'librarian', 'accountant', 'clerk', 'receptionist',
    ];

    private const FULL_ACTIONS = ['admin', 'principal'];

    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereIn('code', self::ROLES)
            ->whereNotNull('abilities_configured_at')
            ->pluck('code', 'id');

        foreach ($roles as $roleId => $code) {
            $abilities = in_array($code, self::FULL_ACTIONS, true)
                ? ['students.incomplete', 'students.incomplete:edit']
                : ['students.incomplete'];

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
        DB::table('role_abilities')->whereIn('ability', ['students.incomplete', 'students.incomplete:edit'])->delete();
        DB::table('user_abilities')->whereIn('ability', ['students.incomplete', 'students.incomplete:edit'])->delete();
    }
};
