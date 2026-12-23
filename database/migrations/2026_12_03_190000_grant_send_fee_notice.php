<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fee defaulters report -> Send notice (owner, 2026-12-03). Roles already
 * edited on Settings -> Permissions do not follow the defaults: the edited
 * admin, principal and accountant get it. Running it again adds nothing twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')
            ->whereIn('code', ['admin', 'principal', 'accountant'])->pluck('id');

        foreach ($roles as $id) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $id, 'ability' => 'fees.defaulters.notify', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (['role_abilities', 'user_abilities'] as $table) {
            DB::table($table)->where('ability', 'fees.defaulters.notify')->delete();
        }
    }
};
