<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Previous year pending fees (owner, 2026-10-24): `fees.previous_dues` - add
 * what a student owes from an earlier year to this year's fees on Collect
 * fees, and take it off while nothing is paid on it. Admin, principal and
 * accountant: adding to a bill is a correction, like fees.adjust. Collecting
 * it needs only fees.collect.
 *
 * A role still on the shipped defaults reads it from Support\Access\
 * Abilities. A role the school already edited on Settings -> Permissions
 * does not follow the defaults, so it is given it here.
 *
 * insertOrIgnore: running it again adds nothing twice.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const ROLES = ['admin', 'principal', 'accountant'];

    public function up(): void
    {
        $now = now();

        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')
            ->whereIn('code', self::ROLES)->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => 'fees.previous_dues', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'fees.previous_dues')->delete();
    }
};
