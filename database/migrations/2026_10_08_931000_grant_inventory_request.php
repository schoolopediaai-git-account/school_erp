<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Ask for items" (inventory.request, M19-31): a teacher or a head asks the
 * store for what they need. Roles still on the shipped defaults read it from
 * Support\Access\Abilities. A role the school already edited on Settings ->
 * Permissions does not follow the defaults, so it is given the same here.
 *
 * insertOrIgnore on the (role, ability) key: running it again, or after a
 * half-finished run, adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ROLES = ['teacher', 'class_teacher', 'lab_assistant', 'head_of_department', 'admin', 'principal'];

    private const ABILITY = 'inventory.request';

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
