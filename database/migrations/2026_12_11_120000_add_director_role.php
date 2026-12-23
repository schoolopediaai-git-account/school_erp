<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Director (owner, 2026-12-11, docs/design/director-app-contract.md 1):
 * reads the fee reports, the accounts dashboard and staff attendance,
 * approves waive offs and concessions, chats and reads notices - mostly on
 * the mobile app.
 *
 * Also the new tick `fees.relief.approve` (approve waive off and concession
 * above the counter limit). Until now that was the principal's by role; a
 * principal role still on the shipped defaults reads it from
 * Support\Access\Abilities, one the school already edited is given it here,
 * so every principal keeps deciding exactly as before.
 *
 * The role is created on the shipped defaults (Abilities::DEFAULTS['director'],
 * abilities_configured_at left empty), like every other shipped role: nothing
 * is copied into role_abilities until the school changes something on
 * Settings -> Permissions. A role with the code `director` the school made
 * itself is left as it is.
 *
 * Every insert is insertOrIgnore on a unique key, so a run stopped halfway is
 * finished by the next one and running it twice adds nothing.
 * database/updates/director-role-2026-12-11.sql does the same on a live DB.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const APPROVE = 'fees.relief.approve';

    public function up(): void
    {
        $now = now();

        DB::table('roles')->insertOrIgnore([
            'code' => 'director',
            'name' => 'Director',
            'scope' => 'staff',
            'description' => 'Reads the fee reports, accounts and staff attendance; approves waive offs',
            'is_system' => true,
            'sort_order' => 35,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $principals = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereNotNull('abilities_configured_at')
            ->where('code', 'principal')
            ->pluck('id');

        foreach ($principals as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::APPROVE, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * Takes the tick back from the principal roles and removes the shipped
     * Director role (and any ticks the school gave it), when nobody holds it.
     */
    public function down(): void
    {
        $principals = DB::table('roles')->where('code', 'principal')->pluck('id');
        DB::table('role_abilities')->whereIn('role_id', $principals)->where('ability', self::APPROVE)->delete();

        $directors = DB::table('roles')->where('code', 'director')->where('is_system', true)->pluck('id');
        if ($directors->isNotEmpty() && ! DB::table('users')->whereIn('role_id', $directors)->exists() && ! DB::table('staff')->whereIn('role_id', $directors)->exists()) {
            DB::table('role_abilities')->whereIn('role_id', $directors)->delete();
            DB::table('roles')->whereIn('id', $directors)->delete();
        }
    }
};
