<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Exam reports' Edit - the report notes (promoted to, remark, height,
 * weight) and the rules the reports are worked out by - goes to the edited
 * roles that make and publish results (results.manage). insertOrIgnore, so
 * running it again adds nothing twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleIds = DB::table('role_abilities')
            ->whereIn('role_id', DB::table('roles')->whereNotNull('abilities_configured_at')->select('id'))
            ->where('ability', 'results.manage')
            ->pluck('role_id');

        foreach ($roleIds as $roleId) {
            foreach (['exams.reports', 'exams.reports:edit'] as $ability) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'exams.reports:edit')->delete();
    }
};
