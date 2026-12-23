<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Library dashboard card (`dashboard.library`, LIBRARY_PLAN.md §10) came
 * after the dashboard sections were handed out (2026_09_29_160000). Staff
 * roles start with every section, so a role the school already edited on
 * Settings -> Permissions - which no longer follows the shipped defaults -
 * is given it here, as every other section was. What it sees does not
 * change: the card still shows only with a Library page as well
 * (DashboardSections). The parent role does not get it, as it got none of
 * the staff sections.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const CARD = 'dashboard.library';

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->whereNotIn('code', ['super_admin', 'parent'])
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::CARD, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // 2026_10_08_501000 gave it to the library roles; only the others are taken back here.
        DB::table('role_abilities')
            ->where('ability', self::CARD)
            ->whereIn('role_id', DB::table('roles')->whereNotIn('code', ['librarian', 'admin', 'principal'])->select('id'))
            ->delete();
    }
};
