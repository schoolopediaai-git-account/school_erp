<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The "Store: waiting for you" dashboard card (`dashboard.store-waiting`,
 * owner 2026-12-13) came after the dashboard sections were handed out. Staff
 * roles start with every section, so a role the school already edited on
 * Settings -> Permissions - which no longer follows the shipped defaults -
 * is given it here, as every other section was. What it sees does not
 * change: the card still shows only with "Pass or refuse store entries"
 * (`inventory.approve`) or "Stock in / Stock out" (`inventory.entry`) as
 * well (DashboardSections). The parent role does not get it.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const CARD = 'dashboard.store-waiting';

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->whereNotIn('code', ['super_admin', 'parent'])
            ->whereIn('scope', ['system', 'staff'])
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::CARD, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::CARD)->delete();
    }
};
