<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `fees.tc_adjust` (owner, 2026-11-19): "TC taken" on Collect fees - close
 * the dues of a student who took a TC without paying, and Undo it. A new
 * permission of its own: admin and principal start with it.
 *
 * A role the school already edited on Settings -> Permissions does not follow
 * the defaults, so admin and principal roles are given it here.
 * insertOrIgnore: running it again adds nothing twice.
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
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => 'fees.tc_adjust', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'fees.tc_adjust')->delete();
    }
};
