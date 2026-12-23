<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every section of the dashboard is now a permission of its own
 * (`dashboard.*`, Support\Dashboard\DashboardSections).
 *
 * A role the school has already edited on Settings -> Permissions no longer
 * follows the shipped defaults, and without this it would open on an empty
 * dashboard tomorrow. So every such role is given every section - what it
 * sees does not change, because each section still shows only with the page
 * behind it - and the parent role the sections of the family dashboard.
 * Roles that follow the defaults already have them.
 *
 * insertOrIgnore on the (role, ability) key, so running it again adds nothing
 * twice.
 */
return new class extends Migration
{
    private const STAFF = [
        'dashboard.welcome',
        'dashboard.figures',
        'dashboard.attendance-chart',
        'dashboard.to-mark',
        'dashboard.fees',
        'dashboard.receipts',
        'dashboard.admissions',
        'dashboard.leave',
        'dashboard.periods',
        'dashboard.notices',
        'dashboard.events',
        'dashboard.todos',
        'dashboard.quick-services',
        'dashboard.children',
    ];

    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const PARENT = [
        'dashboard.welcome',
        'dashboard.figures',
        'dashboard.children',
        'dashboard.notices',
        'dashboard.events',
        'dashboard.quick-services',
    ];

    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereNotNull('abilities_configured_at')
            ->where('code', '!=', 'super_admin')
            ->get(['id', 'code']);

        foreach ($roles as $role) {
            foreach ($role->code === 'parent' ? self::PARENT : self::STAFF as $ability) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $role->id,
                    'ability' => $ability,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', self::STAFF)->delete();
        DB::table('user_abilities')->whereIn('ability', self::STAFF)->delete();
    }
};
