<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "See every class" (students.all) is new, and without it a person now sees
 * only the classes they teach. A role the school has already edited on
 * Settings -> Permissions no longer follows the shipped defaults, so the
 * office and the heads would suddenly see nobody. They are given it once,
 * here - the same roles the defaults give it to. Teachers are not.
 */
return new class extends Migration
{
    private const ROLES = [
        'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department',
        'librarian', 'accountant', 'clerk', 'receptionist',
    ];

    public function up(): void
    {
        $roles = DB::table('roles')
            ->whereIn('code', self::ROLES)
            ->whereNotNull('abilities_configured_at')
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'students.all',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'students.all')->delete();
    }
};
