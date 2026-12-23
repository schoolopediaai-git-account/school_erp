<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Export staff to Excel" (staff.export) is new. A role the school has
 * already edited on Settings -> Permissions no longer follows the shipped
 * defaults, so every such role that has the Staff directory is given it once,
 * here - the same roles the defaults give it to (the directory and the export
 * go together). insertOrIgnore makes a second run harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('id', DB::table('role_abilities')->where('ability', 'staff.view')->select('role_id'))
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'staff.export',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'staff.export')->delete();
    }
};
