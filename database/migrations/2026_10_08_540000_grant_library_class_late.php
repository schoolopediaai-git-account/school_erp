<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A class teacher reads their own class's late library books, read only
 * (LIBRARY_PLAN.md §12): the page `library.class-late`. Roles still on the
 * shipped defaults read it from Support\Access\Abilities (teacher and class
 * teacher). A teacher or class teacher role the school already edited on
 * Settings -> Permissions does not follow the defaults, so it is given here.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')->whereNotNull('abilities_configured_at')->whereIn('code', ['teacher', 'class_teacher'])->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => 'library.class-late', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'library.class-late')->delete();
        DB::table('user_abilities')->where('ability', 'library.class-late')->delete();
    }
};
