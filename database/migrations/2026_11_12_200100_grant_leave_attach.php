<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Attaching a photo or a PDF to a leave (owner, 2026-11-12). Roles still on
 * the shipped defaults read the two new abilities from
 * Support\Access\Abilities. A role the school already edited on Settings ->
 * Permissions does not follow the defaults, so it is given the same here:
 * every role that may apply for its own leave may attach to it, and every
 * role that may send a leave note for a child may attach to that.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const PAIRS = [
        'leave.apply' => 'leave.attach',
        'attendance.child-leave.ask' => 'attendance.child-leave.attach',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PAIRS as $holds => $gets) {
            $roleIds = DB::table('roles')
                ->whereNull('deleted_at')
                ->whereNotNull('abilities_configured_at')
                ->whereIn('id', DB::table('role_abilities')->where('ability', $holds)->select('role_id'))
                ->pluck('id');

            foreach ($roleIds as $roleId) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $gets, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', array_values(self::PAIRS))->delete();
        DB::table('user_abilities')->whereIn('ability', array_values(self::PAIRS))->delete();
    }
};
