<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Leave notes waiting" on the app's home (owner, 2026-11-12): how many
 * parents' leave notes wait for this person's answer (dashboard.leave-notes).
 * Roles still on the shipped defaults read it from Support\Access\Abilities.
 * A role the school already edited on Settings -> Permissions does not follow
 * the defaults, so every such role that may decide leave notes
 * (attendance.child-leave) is given the card here.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const HOLDS = 'attendance.child-leave';

    private const GETS = 'dashboard.leave-notes';

    public function up(): void
    {
        $now = now();

        $roleIds = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('id', DB::table('role_abilities')->where('ability', self::HOLDS)->select('role_id'))
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::GETS, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::GETS)->delete();
        DB::table('user_abilities')->where('ability', self::GETS)->delete();
    }
};
