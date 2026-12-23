<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every card of the dashboard is now a permission of its own (owner,
 * 2026-10-03; Support\Dashboard\DashboardSections):
 *
 *   1. "Key figures" (`dashboard.figures`) becomes a section per figure. A
 *      role or a person holding it - or refused it - holds (or is refused)
 *      every figure instead, so nobody silently gains or loses a card. The
 *      old name is then removed, leaving no dead tick on Permissions.
 *   2. "Collection and expenses" arrives a card at a time: given to admin,
 *      principal and accountant. Other roles do not start with it.
 *   3. The system accountant role takes the accountant's new dashboard: the
 *      money, notices, events and to-do; no attendance, admissions or
 *      figures.
 *
 * Only roles the school already edited on Settings -> Permissions are
 * touched; a role still on the shipped defaults reads them from
 * Support\Access\Abilities. Every step is insertOrIgnore or a delete of a
 * named set, so running it again - or after a half-finished run - changes
 * nothing more.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const FIGURES = [
        'dashboard.figure-students',
        'dashboard.figure-attendance',
        'dashboard.figure-staff-attendance',
        'dashboard.figure-leave',
    ];

    private const MONEY = [
        'dashboard.money-fee-today',
        'dashboard.money-fee-month',
        'dashboard.money-other-income',
        'dashboard.money-expenses',
        'dashboard.money-surplus',
        'dashboard.money-cash-bank',
        'dashboard.money-chart',
        'dashboard.money-approvals',
        'dashboard.money-vendors',
    ];

    private const ACCOUNTANT = [
        'dashboard.welcome',
        'dashboard.fees',
        'dashboard.receipts',
        ...self::MONEY,
        'dashboard.notices',
        'dashboard.events',
        'dashboard.todos',
        'dashboard.quick-services',
    ];

    public function up(): void
    {
        $now = now();

        // 1. The figures, for roles ...
        $roles = DB::table('role_abilities')->where('ability', 'dashboard.figures')->pluck('role_id');
        foreach ($roles as $roleId) {
            foreach (self::FIGURES as $ability) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // ... and for people, granted or refused alike.
        $people = DB::table('user_abilities')->where('ability', 'dashboard.figures')->get(['user_id', 'granted']);
        foreach ($people as $row) {
            foreach (self::FIGURES as $ability) {
                DB::table('user_abilities')->insertOrIgnore(['user_id' => $row->user_id, 'ability' => $ability, 'granted' => $row->granted, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        DB::table('role_abilities')->where('ability', 'dashboard.figures')->delete();
        DB::table('user_abilities')->where('ability', 'dashboard.figures')->delete();

        // 2. The money cards.
        $finance = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->whereIn('code', ['admin', 'principal', 'accountant'])
            ->pluck('id');
        foreach ($finance as $roleId) {
            foreach (self::MONEY as $ability) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // 3. The accountant's dashboard: exactly their set of sections.
        $accountant = DB::table('roles')->where('code', 'accountant')->whereNotNull('abilities_configured_at')->value('id');
        if ($accountant !== null) {
            DB::table('role_abilities')
                ->where('role_id', $accountant)
                ->where('ability', 'like', 'dashboard.%')
                ->where('ability', '!=', 'dashboard.view')
                ->whereNotIn('ability', self::ACCOUNTANT)
                ->delete();

            foreach (self::ACCOUNTANT as $ability) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $accountant, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    /**
     * Back to one "Key figures" for whoever holds any figure, and no money
     * cards. The accountant's other sections are not given back: which ones
     * the school had is not known any more - tick them on Permissions.
     */
    public function down(): void
    {
        $now = now();

        foreach (DB::table('role_abilities')->whereIn('ability', self::FIGURES)->distinct()->pluck('role_id') as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => 'dashboard.figures', 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (DB::table('user_abilities')->whereIn('ability', self::FIGURES)->get(['user_id', 'granted']) as $row) {
            DB::table('user_abilities')->insertOrIgnore(['user_id' => $row->user_id, 'ability' => 'dashboard.figures', 'granted' => $row->granted, 'created_at' => $now, 'updated_at' => $now]);
        }

        DB::table('role_abilities')->whereIn('ability', [...self::FIGURES, ...self::MONEY])->delete();
        DB::table('user_abilities')->whereIn('ability', [...self::FIGURES, ...self::MONEY])->delete();
    }
};
