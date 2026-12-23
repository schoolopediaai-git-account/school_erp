<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A notice can now be addressed to a student, and a student's notice is read
 * by their parents - so the parent role reads notices (notices.view).
 *
 * A parent role the school has already edited on Settings -> Permissions no
 * longer follows the shipped defaults, so it is given the page here. View
 * only: writing stays with the admin and the principal. What a parent then
 * sees on it is only what is addressed to them or their children
 * (NoticeService::visibleTo) - never a staff notice.
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds nothing
 * twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parents = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->where('code', 'parent')
            ->pluck('id');

        foreach ($parents as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'notices.view',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $parents = DB::table('roles')->where('code', 'parent')->pluck('id');

        DB::table('role_abilities')->whereIn('role_id', $parents)->where('ability', 'notices.view')->delete();
    }
};
