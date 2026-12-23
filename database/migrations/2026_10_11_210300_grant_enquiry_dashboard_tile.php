<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The "Follow ups today" dashboard figure (M23-25) is a section of its own,
 * `dashboard.figure-enquiries`, one of the figure tiles. Roles on the shipped
 * defaults get every figure already (Support\Access\Abilities); a role the
 * school edited on Settings -> Permissions is given it here, as the other
 * figures were (2026_10_03_200000). The parent role does not get it: it is
 * staff work.
 * What anyone sees does not change: the tile still needs the Enquiries page
 * (`admissions.enquiries`) as well (DashboardSections).
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    private const SECTION = 'dashboard.figure-enquiries';

    public function up(): void
    {
        $now = now();

        $roleIds = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->whereNotIn('code', ['super_admin', 'parent'])
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::SECTION, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::SECTION)->delete();
        DB::table('user_abilities')->where('ability', self::SECTION)->delete();
    }
};
