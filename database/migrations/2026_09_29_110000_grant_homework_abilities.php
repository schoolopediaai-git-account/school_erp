<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Homework is a new page (homework.view) with Add, Edit and Delete.
 *
 * A role the school has already edited on Settings -> Permissions no longer
 * follows the shipped defaults. Such a role is given Homework with all three
 * actions when it can mark attendance - the people who stand in front of a
 * class - and the parent role is given Homework to read. Every other role is
 * left for the school to tick.
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds nothing
 * twice.
 */
return new class extends Migration
{
    private const TEACHING = ['homework.view', 'homework.view:add', 'homework.view:edit', 'homework.view:delete'];

    public function up(): void
    {
        $configured = DB::table('roles')->whereNotNull('abilities_configured_at');

        $teaching = DB::table('role_abilities')
            ->whereIn('role_id', (clone $configured)->select('id'))
            ->where('ability', 'attendance.mark')
            ->pluck('role_id');

        $parents = (clone $configured)->where('code', 'parent')->pluck('id');

        $grant = function ($roleIds, array $abilities) {
            foreach ($roleIds as $roleId) {
                foreach ($abilities as $ability) {
                    DB::table('role_abilities')->insertOrIgnore([
                        'role_id' => $roleId,
                        'ability' => $ability,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        };

        $grant($teaching, self::TEACHING);
        $grant($parents, ['homework.view']);
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', self::TEACHING)->delete();
        DB::table('user_abilities')->whereIn('ability', self::TEACHING)->delete();
    }
};
