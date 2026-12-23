<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Examination -> Admit cards is a new page, `exams.admit-cards`. The shipped
 * defaults give it to every teacher and every office role (Abilities::TEACHER),
 * but a role the school has already edited on Settings -> Permissions no
 * longer follows the defaults - so those roles are given it here, once.
 * Roles not yet edited need nothing. The same grant, as plain SQL for a live
 * server, is database/updates/admit-cards-2026-10-10.sql.
 */
return new class extends Migration
{
    private const ABILITY = 'exams.admit-cards';

    /** The role codes whose defaults carry the ability (Abilities::DEFAULTS). */
    private const ROLES = [
        'admin', 'principal', 'vice_principal', 'coordinator', 'head_of_department',
        'class_teacher', 'teacher', 'librarian', 'counsellor', 'lab_assistant',
        'accountant', 'clerk', 'receptionist', 'nurse',
    ];

    public function up(): void
    {
        $roleIds = DB::table('roles')->whereIn('code', self::ROLES)->whereNotNull('abilities_configured_at')->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => self::ABILITY,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::ABILITY)->delete();
    }
};
