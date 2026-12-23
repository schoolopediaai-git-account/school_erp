<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * accounts.companies (plan §5.6): Companies setup and every multi-company
 * setting - admin and principal only. A role the school has already edited
 * on Settings -> Permissions no longer follows the shipped defaults, so it is
 * given the ability here once; roles not yet edited read the defaults
 * (Abilities::DEFAULTS) and need nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['admin', 'principal'] as $code) {
            $roleId = DB::table('roles')->where('code', $code)->whereNotNull('abilities_configured_at')->value('id');

            if ($roleId === null) {
                continue;
            }

            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'accounts.companies',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'accounts.companies')->delete();
    }
};
