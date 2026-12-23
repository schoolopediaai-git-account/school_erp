<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Chat settings gets a tick of its own, chat.settings, apart from Chat log
 * (chat.view_logs) - owner, 2026-11-13; docs/design/staff-chat-plan.md 3.1.
 * Until now one tick, chat.view_logs, opened both pages.
 *
 * Roles still on the shipped defaults read chat.settings from
 * Support\Access\Abilities (the principal). Here, so nobody loses the page
 * they could open yesterday:
 *
 *  - every staff role that holds chat.view_logs in role_abilities (a role
 *    the school edited on Settings -> Permissions) gets chat.settings too;
 *  - every per-person choice in user_abilities on chat.view_logs (Login
 *    access page) is copied to chat.settings, allowed or taken away alike -
 *    a person whose Chat log was taken away could not open Chat settings
 *    either, and still cannot.
 *
 * Super admin always has everything and is never stored. Parents and
 * students never get it (only staff roles are read; chat.* is staff only).
 * No phone token changes: Chat settings is a web page only, the API never
 * changes the settings.
 *
 * insertOrIgnore on the (role, ability) and (user, ability) keys, so a row
 * already there - one the school set itself - is left as it is, and running
 * it again changes nothing. docs/design/staff-chat-main-update.sql part 6
 * does the same for a live server.
 */
return new class extends Migration
{
    private const FROM = 'chat.view_logs';

    private const TO = 'chat.settings';

    public function up(): void
    {
        $now = now();

        $roleIds = DB::table('role_abilities')
            ->join('roles', 'roles.id', '=', 'role_abilities.role_id')
            ->where('role_abilities.ability', self::FROM)
            ->whereNull('roles.deleted_at')
            ->whereIn('roles.scope', ['system', 'staff'])
            ->where('roles.code', '<>', 'super_admin')
            ->orderBy('role_abilities.role_id')
            ->pluck('role_abilities.role_id');

        foreach ($roleIds as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => self::TO,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $choices = DB::table('user_abilities')
            ->join('users', 'users.id', '=', 'user_abilities.user_id')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->where('user_abilities.ability', self::FROM)
            ->whereIn('roles.scope', ['system', 'staff'])
            ->orderBy('user_abilities.user_id')
            ->get(['user_abilities.user_id', 'user_abilities.granted']);

        foreach ($choices as $choice) {
            DB::table('user_abilities')->insertOrIgnore([
                'user_id' => $choice->user_id,
                'ability' => self::TO,
                'granted' => (bool) $choice->granted,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::TO)->delete();
        DB::table('user_abilities')->where('ability', self::TO)->delete();
    }
};
