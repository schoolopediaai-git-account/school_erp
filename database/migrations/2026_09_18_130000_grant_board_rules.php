<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Board rules (M01-05) are the admin's and the principal's, like School
 * details. A role the school has already edited is given the new page once;
 * roles nobody has edited get it from the defaults (Abilities::DEFAULTS).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('roles')->whereIn('code', ['admin', 'principal'])->whereNotNull('abilities_configured_at')->pluck('id') as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId, 'ability' => 'settings.board', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'settings.board')->delete();
    }
};
