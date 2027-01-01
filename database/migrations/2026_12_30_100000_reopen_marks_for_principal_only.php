<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Opening a submitted marks list again (`exam.marks.reopen`) is the
 * principal's and the super admin's only (owner, 2026-12-30). It used to come
 * by default to the admin, vice principal, coordinator and head of department
 * too. Roles still on the shipped defaults follow Abilities::DEFAULTS; a role
 * the school already edited keeps its own list, so the tick is taken off here,
 * and off the people given it by name. The super admin holds every ability
 * without a row.
 *
 * Running it again changes nothing.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const TICK = 'exam.marks.reopen';

    public function up(): void
    {
        $principals = DB::table('roles')->where('code', 'principal')->pluck('id');
        $keep = DB::table('roles')->whereIn('code', ['principal', 'super_admin'])->pluck('id');

        DB::table('role_abilities')->where('ability', self::TICK)->whereNotIn('role_id', $keep)->delete();

        DB::table('user_abilities')
            ->where('ability', self::TICK)
            ->where('granted', true)
            ->whereNotIn('user_id', DB::table('users')->whereIn('role_id', $keep)->select('id'))
            ->delete();

        $now = now();

        foreach (DB::table('roles')->whereIn('id', $principals)->whereNull('deleted_at')->whereNotNull('abilities_configured_at')->pluck('id') as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::TICK, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /** Who had the tick before is not kept, so it is given back by hand on Permissions. */
    public function down(): void {}
};
