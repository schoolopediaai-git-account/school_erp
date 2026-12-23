<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The fees card and the "Homework due" card on a parent's app home are
 * sections of their own now (`dashboard.child-fees`, `dashboard.child-homework`,
 * Support\Dashboard\DashboardSections); before, they followed the child's
 * records alone. A role still on the shipped defaults reads them from
 * Support\Access\Abilities. A role the school already edited on Settings ->
 * Permissions does not follow the defaults, so it is given both here - the
 * parent role, so every parent sees tomorrow what they see today, and the
 * staff roles, which start with every section (they only ever show on a
 * parent's login, like `dashboard.children`).
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing
 * twice, and a migration stopped halfway is finished by the next run.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const CARDS = ['dashboard.child-fees', 'dashboard.child-homework'];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->where('code', '!=', 'super_admin')
            ->pluck('id');

        foreach ($roles as $roleId) {
            foreach (self::CARDS as $card) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $card, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', self::CARDS)->delete();
        DB::table('user_abilities')->whereIn('ability', self::CARDS)->delete();
    }
};
