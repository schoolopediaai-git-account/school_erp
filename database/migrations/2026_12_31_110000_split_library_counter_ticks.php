<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Give / take back books gets two ticks of their own, "Give more days"
 * (`library.counter:renew`) and "Remove a fine or mark it paid"
 * (`library.counter:fine`) (owner, 2026-12-31); both went with its Edit
 * before. So nobody's access changes, every role the school already edited on
 * Settings -> Permissions and every person's own tick on Login access that
 * holds that Edit is given both - a person's "taken away" stays taken away.
 * Roles still on the shipped defaults follow PageActions::EVERYDAY.
 *
 * insertOrIgnore on the (role, ability) and (user, ability) keys: running it
 * again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const FROM = 'library.counter:edit';

    private const TICKS = ['library.counter:renew', 'library.counter:fine'];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('role_abilities')
            ->join('roles', 'roles.id', '=', 'role_abilities.role_id')
            ->whereNull('roles.deleted_at')
            ->whereNotNull('roles.abilities_configured_at')
            ->where('role_abilities.ability', self::FROM)
            ->pluck('role_abilities.role_id');
        $people = DB::table('user_abilities')->where('ability', self::FROM)->get(['user_id', 'granted']);

        foreach (self::TICKS as $tick) {
            foreach ($roles as $roleId) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $tick, 'created_at' => $now, 'updated_at' => $now]);
            }

            foreach ($people as $row) {
                DB::table('user_abilities')->insertOrIgnore(['user_id' => $row->user_id, 'ability' => $tick, 'granted' => $row->granted, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', self::TICKS)->delete();
        DB::table('user_abilities')->whereIn('ability', self::TICKS)->delete();
    }
};
