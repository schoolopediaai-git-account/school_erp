<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Manage staff logins" is new. A role the school has already edited on
 * Settings -> Permissions no longer follows the shipped defaults, so admin and
 * principal - the two it is meant for - are given it once, here. insertOrIgnore
 * makes a second run harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereIn('code', ['admin', 'principal'])
            ->whereNotNull('abilities_configured_at')
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'staff.logins',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'staff.logins')->delete();
    }
};
