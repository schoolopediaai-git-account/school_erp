<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Import old fee payments (owner, 2026-11-06): `fees.import` - the Student
 * fees page that makes the Excel from Fee setup and brings the fees a school
 * took before the ERP in as receipts. Admin, principal and accountant to
 * start; Settings -> Permissions gives it to anyone else.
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
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => 'fees.import', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'fees.import')->delete();
    }
};
