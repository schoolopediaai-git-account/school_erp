<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Transport fees button on Collect fees gets a tick of its own,
 * `fees.transport` (owner, 2026-12-22); it went with Fee setup's Add before.
 * So nobody's access changes, every role the school already edited on
 * Settings -> Permissions and every person's own tick on Login access that
 * holds Fee setup's Add (`fees.setup:add`) is given the new tick too - a
 * person's "taken away" stays taken away. Roles still on the shipped defaults
 * follow Abilities::DEFAULTS, where admin and principal have it.
 *
 * insertOrIgnore on the (role, ability) and (user, ability) keys: running it
 * again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const FROM = 'fees.setup:add';

    private const TICK = 'fees.transport';

    public function up(): void
    {
        $now = now();

        $roles = DB::table('role_abilities')
            ->join('roles', 'roles.id', '=', 'role_abilities.role_id')
            ->whereNull('roles.deleted_at')
            ->whereNotNull('roles.abilities_configured_at')
            ->where('role_abilities.ability', self::FROM)
            ->pluck('role_abilities.role_id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::TICK, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (DB::table('user_abilities')->where('ability', self::FROM)->get(['user_id', 'granted']) as $row) {
            DB::table('user_abilities')->insertOrIgnore(['user_id' => $row->user_id, 'ability' => self::TICK, 'granted' => $row->granted, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::TICK)->delete();
        DB::table('user_abilities')->where('ability', self::TICK)->delete();
    }
};
