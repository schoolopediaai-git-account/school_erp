<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Parents get the school assistant (owner, 2026-10-16): it answers them about
 * their own children only - attendance, fees due, homework, notices - and
 * never changes anything.
 *
 * A parent role still on the shipped defaults reads `chatbot.use` from
 * Support\Access\Abilities. A parent role the school already edited on
 * Settings -> Permissions does not follow the defaults, so it is given the
 * ability here; the admin can untick it there like any other.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing
 * twice, and a migration stopped halfway is finished by the next run.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ABILITY = 'chatbot.use';

    private const ROLE = 'parent';

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->where('code', self::ROLE)
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * Takes it back from the parent roles only - staff roles had it long
     * before this migration and keep it.
     */
    public function down(): void
    {
        $roles = DB::table('roles')->where('code', self::ROLE)->pluck('id');

        DB::table('role_abilities')->whereIn('role_id', $roles)->where('ability', self::ABILITY)->delete();
    }
};
