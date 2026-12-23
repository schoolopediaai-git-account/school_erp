<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Today's attendance (child)" (`dashboard.child-today`, owner 2026-12-23):
 * the big Present / Absent / Not marked card on a parent's app home, a tick
 * of its own apart from "My children" (which drew it until now).
 *
 * Not given to the parent role: a parent sees it only once the school ticks
 * it on Settings -> Permissions (a teacher switched to Parent reads the
 * parent role's ticks too). Staff roles start with every section, so a staff
 * role the school already edited is given it here, as every other section
 * was. A parent role still on the shipped defaults reads it from
 * Support\Access\Abilities, which leaves it out.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 * database/updates/dashboard-cards-2026-12-23.sql does the same on a live DB.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const CARD = 'dashboard.child-today';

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
