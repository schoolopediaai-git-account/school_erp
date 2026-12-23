<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Character certificates" (students.character) is a new page, with Add
 * (issue, to one student or a whole class), Edit (the school's template) and
 * Delete (cancel an issued certificate).
 *
 * A role the school has already edited on Settings -> Permissions no longer
 * follows the shipped defaults. Such a role is given the new page as it holds
 * Transfer certificates - the page, and each of Add, Edit and Delete it
 * already has there - since the same office writes both. A role without the
 * TC page is left for the school to tick.
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds nothing
 * twice.
 */
return new class extends Migration
{
    private const PAIRS = [
        'students.tc' => 'students.character',
        'students.tc:add' => 'students.character:add',
        'students.tc:edit' => 'students.character:edit',
        'students.tc:delete' => 'students.character:delete',
    ];

    public function up(): void
    {
        $configured = DB::table('roles')->whereNotNull('abilities_configured_at')->pluck('id');

        foreach (self::PAIRS as $tc => $character) {
            $roles = DB::table('role_abilities')
                ->whereIn('role_id', $configured)
                ->where('ability', $tc)
                ->pluck('role_id');

            foreach ($roles as $roleId) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId,
                    'ability' => $character,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', array_values(self::PAIRS))->delete();
        DB::table('user_abilities')->whereIn('ability', array_values(self::PAIRS))->delete();
    }
};
