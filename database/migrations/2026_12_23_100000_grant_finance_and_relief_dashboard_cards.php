<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard cards, owner 2026-12-23.
 *
 * 1. The finance cards - "Collection and expenses" (six totals, the income
 *    and expense chart, vouchers waiting, vendor bills) and "This month's
 *    salary" - on the director's and the principal's dashboard, web and app.
 *    Since then each card needs only its own tick, no Accounts or Payroll
 *    page (DashboardSections).
 * 2. The new "Waive off approvals" card (`dashboard.relief-approvals`): the
 *    principal's and the accountant's, not the director's - who no longer
 *    sees it just for holding "Approve waive off and concession".
 *
 * Roles still on the shipped defaults read these from Support\Access\
 * Abilities; a role the school already edited on Settings -> Permissions is
 * given them here. Any other role or person gets them by a tick on
 * Permissions or Login access.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 * database/updates/dashboard-cards-2026-12-23.sql does the same on a live DB.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const FINANCE = [
        'dashboard.money-fee-today',
        'dashboard.money-fee-month',
        'dashboard.money-other-income',
        'dashboard.money-expenses',
        'dashboard.money-surplus',
        'dashboard.money-cash-bank',
        'dashboard.money-chart',
        'dashboard.money-approvals',
        'dashboard.money-vendors',
        'dashboard.payroll',
    ];

    private const RELIEF = 'dashboard.relief-approvals';

    public function up(): void
    {
        $now = now();

        $grant = function (array $codes, array $abilities) use ($now): void {
            $roles = DB::table('roles')
                ->whereNull('deleted_at')
                ->whereNotNull('abilities_configured_at')
                ->whereIn('code', $codes)
                ->pluck('id');

            foreach ($roles as $roleId) {
                foreach ($abilities as $ability) {
                    DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        };

        $grant(['director', 'principal'], self::FINANCE);
        $grant(['principal', 'accountant'], [self::RELIEF]);
    }

    /** The director had no finance card before; the principal keeps them. */
    public function down(): void
    {
        $directors = DB::table('roles')->where('code', 'director')->pluck('id');
        DB::table('role_abilities')->whereIn('role_id', $directors)->whereIn('ability', self::FINANCE)->delete();
        DB::table('role_abilities')->where('ability', self::RELIEF)->delete();
    }
};
