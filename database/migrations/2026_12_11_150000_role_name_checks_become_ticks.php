<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permissions follow the ticks, not the role's name (owner, 2026-12-11):
 * three things that were one role's by name become ticks on Settings ->
 * Permissions, so a school can give them to any role or person.
 *
 *   - settings.permissions.system (Give System permissions) and
 *     settings.menu-order (Menu order): the principal's by role until now;
 *   - accounts.companies.all (See every accounts company): the admin's by
 *     role until now.
 *
 * A role still on the shipped defaults reads them from
 * Support\Access\Abilities::DEFAULTS. A principal or admin role the school
 * already edited is given them here, so nobody loses anything.
 *
 * insertOrIgnore on the unique (role_id, ability): running it twice adds
 * nothing. database/updates/role-ticks-2026-12-11.sql does the same on a
 * live DB.
 */
return new class extends Migration
{
    /** Written out rather than read from the classes: a migration must not change when the code does. */
    private const GIVE = [
        'principal' => ['settings.permissions.system', 'settings.menu-order'],
        'admin' => ['accounts.companies.all'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::GIVE as $code => $abilities) {
            $roles = DB::table('roles')
                ->whereNull('deleted_at')
                ->whereNotNull('abilities_configured_at')
                ->where('code', $code)
                ->pluck('id');

            foreach ($roles as $roleId) {
                foreach ($abilities as $ability) {
                    DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::GIVE as $code => $abilities) {
            $roles = DB::table('roles')->where('code', $code)->pluck('id');
            DB::table('role_abilities')->whereIn('role_id', $roles)->whereIn('ability', $abilities)->delete();
        }
    }
};
