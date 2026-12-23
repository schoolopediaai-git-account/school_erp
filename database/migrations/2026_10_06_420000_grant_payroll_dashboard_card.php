<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "This month's salary" (`dashboard.payroll`, payroll design §10) is a new
 * dashboard card. Roles still on the shipped defaults read it from
 * Support\Access\Abilities (admin, principal and the accountant - the payroll
 * desk). A role the school already edited on Settings -> Permissions does not
 * follow the defaults, so those three are given the card here. It still shows
 * only with Payroll (`payroll.view`) as well (DashboardSections).
 *
 * insertOrIgnore on the (role, ability) key: running it again, or after a
 * half-finished run, adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const CARD = 'dashboard.payroll';

    private const ROLES = ['admin', 'principal', 'accountant'];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('code', self::ROLES)
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::CARD, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::CARD)->delete();
        DB::table('user_abilities')->where('ability', self::CARD)->delete();
    }
};
