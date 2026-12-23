<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Front desk -> Visitor report (frontdesk.visitors.report). Roles still on
 * the shipped defaults read it from Support\Access\Abilities. A role the
 * school already edited on Settings -> Permissions does not follow the
 * defaults, so it is given the report here - the roles that keep the front
 * desk, not the gate (security) - and only while the role still has the
 * visitor book itself.
 *
 * A web page only: no phone token needs it.
 *
 * insertOrIgnore on the (role, ability) key: running it again adds nothing twice.
 */
return new class extends Migration
{
    private const ABILITY = 'frontdesk.visitors.report';

    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ROLES = ['admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department', 'clerk', 'receptionist'];

    public function up(): void
    {
        $now = now();

        // Only a role that still keeps the visitor book: one the school took
        // the visitor book away from is not handed its report.
        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')->whereIn('code', self::ROLES)
            ->whereExists(fn ($q) => $q->from('role_abilities')->whereColumn('role_abilities.role_id', 'roles.id')->where('role_abilities.ability', 'frontdesk.visitors'))
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::ABILITY)->delete();
        DB::table('user_abilities')->where('ability', self::ABILITY)->delete();
    }
};
