<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A push to the principal each time a staff member comes in (owner,
 * 2026-12-15): the new tick attendance.staff.arrival-push, given to every
 * principal role whose ticks were already set (roles still on the code's
 * defaults get it from Abilities).
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ABILITY = 'attendance.staff.arrival-push';

    public function up(): void
    {
        $now = now();

        $principals = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->where('code', 'principal')
            ->pluck('id');

        foreach ($principals as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::ABILITY)->delete();
        DB::table('user_abilities')->where('ability', self::ABILITY)->delete();
    }
};
