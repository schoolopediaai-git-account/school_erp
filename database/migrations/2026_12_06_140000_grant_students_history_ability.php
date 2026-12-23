<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Students -> Student history (students.history) is new (owner, 2026-12-06):
 * one student's every year. A role the school has already edited on
 * Settings -> Permissions no longer follows the shipped defaults, so it would
 * not see the new page. It is given once, here, to the roles the defaults
 * give it to (Abilities: OFFICE and the teacher). A teacher sees only
 * students who were once in their class (StudentHistoryService::visible).
 *
 * The same rows for a live database: database/student-history-update.sql.
 */
return new class extends Migration
{
    private const ROLES = [
        'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department',
        'class_teacher', 'teacher', 'librarian', 'accountant', 'clerk', 'receptionist',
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
                'ability' => 'students.history',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'students.history')->delete();
    }
};
