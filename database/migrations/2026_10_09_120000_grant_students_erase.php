<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Erase students for good" (students.erase). An admin role still on the
 * shipped defaults reads it from Support\Access\Abilities. An admin role the
 * school already edited on Settings -> Permissions does not follow the
 * defaults, so it is given the same here - the owner wants it shown on the
 * live site (2026-10-09).
 *
 * insertOrIgnore on the (role, ability) key: running it again, or after a
 * half-finished run, adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ROLES = ['admin'];

    private const ABILITY = 'students.erase';

    public function up(): void
    {
        $now = now();

        $roleIds = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')->whereIn('code', self::ROLES)->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::ABILITY)->delete();
        DB::table('user_abilities')->where('ability', self::ABILITY)->delete();
    }
};
