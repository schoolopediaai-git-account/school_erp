<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Students -> Bulk edit (students.bulk-edit) and Students -> Student change log
 * (students.change-log) are new (owner, 2026-12-08). A role the school has
 * already edited on Settings -> Permissions no longer follows the shipped
 * defaults, so it would not see the new pages. They are given once, here, to
 * the roles the defaults give them to (Abilities: ADMIN).
 *
 * The same rows for a live database: database/student-bulk-edit-update.sql.
 */
return new class extends Migration
{
    private const ROLES = ['admin', 'principal'];

    private const ABILITIES = ['students.bulk-edit', 'students.change-log'];

    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereIn('code', self::ROLES)
            ->whereNotNull('abilities_configured_at')
            ->pluck('id');

        foreach ($roles as $roleId) {
            foreach (self::ABILITIES as $ability) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId,
                    'ability' => $ability,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', self::ABILITIES)->delete();
    }
};
