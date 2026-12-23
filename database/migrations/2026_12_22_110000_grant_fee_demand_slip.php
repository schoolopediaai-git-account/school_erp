<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New tick `reports.fees.demand-slip`: print the ticked dues on Fee dues and
 * Fee defaulters as a fee demand slip for the parent (owner, 2026-12-22).
 * The owner wants it on by default for the accountant, admin and principal.
 * Roles still on the shipped defaults get it from Abilities::DEFAULTS; a role
 * the school already edited on Settings -> Permissions keeps its own list, so
 * those three are given the tick here.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const TICK = 'reports.fees.demand-slip';

    private const ROLES = ['admin', 'principal', 'accountant'];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('code', self::ROLES)
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::TICK, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::TICK)->delete();
        DB::table('user_abilities')->where('ability', self::TICK)->delete();
    }
};
