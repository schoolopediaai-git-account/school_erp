<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Pay monthly instead of quarterly" (fees.split, owner 2026-10-13). Roles
 * still on the shipped defaults read it from Support\Access\Abilities. A role
 * the school already edited on Settings -> Permissions does not follow the
 * defaults, so it is given the same here: admin, principal and accountant
 * (plan section 7, question 3).
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ABILITY = 'fees.split';

    private const ROLES = ['admin', 'principal', 'accountant'];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')->whereIn('code', self::ROLES)->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::ABILITY)->delete();
        DB::table('user_abilities')->where('ability', self::ABILITY)->delete();
    }
};
