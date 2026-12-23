<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `fees.refund.instalment` (owner, 2026-11-19): refund ticked instalments
 * from a student's fee record. A new permission of its own - only admin and
 * principal start with it; the school gives it to anybody else on Settings ->
 * Permissions.
 *
 * A role still on the shipped defaults reads it from Support\Access\Abilities.
 * A role the school already edited does not follow the defaults, so admin and
 * principal roles are given it here. insertOrIgnore: running it again adds
 * nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ROLES = ['admin', 'principal'];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')
            ->whereIn('code', self::ROLES)->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => 'fees.refund.instalment', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'fees.refund.instalment')->delete();
    }
};
