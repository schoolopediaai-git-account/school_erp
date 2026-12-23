<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Can be given tasks" (todo.receive, owner 2026-12-11): who can be handed a
 * task on To-do was every staff role but super admin, admin and principal, by
 * name. It is a tick now. A role still on the shipped defaults reads it from
 * Support\Access\Abilities::defaults; every staff role the school already
 * edited, other than admin and principal, is given it here, so nobody who
 * could be given tasks stops being in the list.
 *
 * insertOrIgnore on the unique (role_id, ability): running it twice adds
 * nothing. database/updates/todo-receive-2026-12-11.sql does the same live.
 */
return new class extends Migration
{
    private const ABILITY = 'todo.receive';

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->where('scope', 'staff')
            ->whereNotIn('code', ['admin', 'principal'])
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::ABILITY)->delete();
    }
};
