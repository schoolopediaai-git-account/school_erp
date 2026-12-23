<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Smart class -> Games (docs/design/smart-class-games-plan.md 7 Q9, 9.2):
 * the four new staff abilities - games.manage (games on class books),
 * games.general (games on general books), games.report (the Game report)
 * and games.settings (Settings -> Games settings, plan 7a).
 *
 * Roles still on the shipped defaults read them from Support\Access\Abilities
 * (admin and principal start with all four; every other role is ticked by
 * the school on Settings -> Permissions). An admin or principal role the
 * school already edited does not follow the defaults, so it is given them
 * here. Super admin always has everything and is never stored.
 *
 * These are web pages only (Manage Games, Game report, Games settings), so phone tokens are
 * not touched.
 *
 * insertOrIgnore on the (role, ability) key: running it again changes nothing.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ABILITIES = ['games.manage', 'games.general', 'games.report', 'games.settings'];

    private const ROLES = ['admin', 'principal'];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('code', self::ROLES)
            ->pluck('id');

        foreach ($roles as $roleId) {
            foreach (self::ABILITIES as $ability) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', self::ABILITIES)->delete();
        DB::table('user_abilities')->whereIn('ability', self::ABILITIES)->delete();
    }
};
