<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "See every notice sent" (notices.all) is new (owner, 2026-12-04): without
 * it a sender sees only their own notices on the Notice board. A role the
 * school has already edited on Settings -> Permissions no longer follows the
 * shipped defaults, so admin and principal would suddenly see only their
 * own. They are given it once, here - the roles the defaults give it to.
 */
return new class extends Migration
{
    private const ROLES = ['admin', 'principal'];

    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereIn('code', self::ROLES)
            ->whereNotNull('abilities_configured_at')
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'notices.all',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'notices.all')->delete();
    }
};
