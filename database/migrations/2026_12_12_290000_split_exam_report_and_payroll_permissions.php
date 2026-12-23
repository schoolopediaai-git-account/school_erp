<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Exam reports and Payroll, each dropdown entry its own tick (owner,
 * 2026-12-12; Support\Access\SplitPages). The dropdown's own tick stays and
 * keeps its first entry; whoever had it - a role the school edited, or a
 * person's own tick on Login access, given or taken away - gets every other
 * entry the same way, so nobody's access changes.
 *
 * The live copy is database/update-1.42.0-to-1.42.1.sql.
 */
return new class extends Migration
{
    private const MAP = [
        'exams.reports' => [
            'exams.report.marksheet',
            'exams.report.ia-9-10',
            'exams.report.combine',
            'exams.report.tabulation',
            'exams.report.cards',
            'exams.report.udise',
            'exams.report.toolsheets',
            'exams.report.academic',
            'exams.report.activity',
            'exams.report.notes',
        ],
        'payroll.view' => [
            'payroll.advances',
            'payroll.statutory',
            'payroll.reports',
        ],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::MAP as $old => $new) {
            foreach (DB::table('role_abilities')->where('ability', $old)->pluck('role_id') as $roleId) {
                DB::table('role_abilities')->insertOrIgnore(array_map(
                    fn (string $ability) => ['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now],
                    $new,
                ));
            }

            foreach (DB::table('user_abilities')->where('ability', $old)->get(['user_id', 'granted']) as $row) {
                DB::table('user_abilities')->insertOrIgnore(array_map(
                    fn (string $ability) => ['user_id' => $row->user_id, 'ability' => $ability, 'granted' => $row->granted, 'created_at' => $now, 'updated_at' => $now],
                    $new,
                ));
            }
        }
    }

    public function down(): void
    {
        foreach (self::MAP as $new) {
            DB::table('role_abilities')->whereIn('ability', $new)->delete();
            DB::table('user_abilities')->whereIn('ability', $new)->delete();
        }
    }
};
