<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fees -> RTE claims is a new page, `fees.rte`, and "Apply RTE now" on Collect
 * fees its Edit action, `fees.rte:edit`. A role the school has already edited
 * on Settings -> Permissions no longer follows the shipped defaults, so admin,
 * principal and accountant are given both here once - the roles the defaults
 * give them to (Abilities::DEFAULTS). Roles not yet edited need nothing.
 */
return new class extends Migration
{
    private const ABILITIES = ['fees.rte', 'fees.rte:edit'];

    public function up(): void
    {
        foreach (['admin', 'principal', 'accountant'] as $code) {
            $roleId = DB::table('roles')->where('code', $code)->whereNotNull('abilities_configured_at')->value('id');

            if ($roleId === null) {
                continue;
            }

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
