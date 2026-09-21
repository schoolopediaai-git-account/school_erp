<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nothing a page removes leaves the database: Remove is a soft delete, for
 * every record a person can remove from a screen (owner, 2026-09-21).
 *
 * A soft-deleted row still holds its code or name, so a unique key on it
 * would stop the school ever using that code again. Each such key gains an
 * `alive` column - 1 while the row lives, NULL once it is removed - and
 * because a unique index never compares NULLs, a removed row stops counting
 * without anything being renamed. Restoring sets it back to 1, and is refused
 * if a live row has taken the code meanwhile (Concerns\SoftDeletesKeepingKeys).
 *
 * Resumable: every step checks before it acts, and the new index is built
 * before the old one is dropped, so a foreign key leaning on the old index is
 * never left without one.
 */
return new class extends Migration
{
    /** table => [old unique index => columns], or [] for a table with no unique key */
    private const TABLES = [
        'holidays' => ['uq_holidays_school_date' => ['school_id', 'date']],
        'fee_heads' => ['uq_fee_heads_code' => ['school_id', 'code']],
        'lookups' => ['uq_lookup' => ['school_id', 'type', 'code']],
        'roles' => ['roles_code_unique' => ['code']],
        'school_classes' => ['uq_school_classes_school_code' => ['school_id', 'code']],
        'sections' => ['uq_sections_school_name' => ['school_id', 'name']],
        'academic_sessions' => ['uq_academic_sessions_school_name' => ['school_id', 'name']],
        'exams' => ['uq_exams_session_code' => ['academic_session_id', 'code']],
        'leave_types' => ['uq_leave_types_school_code' => ['school_id', 'code']],
        'report_card_templates' => ['uq_report_card_template_name' => ['school_id', 'name']],
        'result_setups' => ['uq_result_setup_name' => ['academic_session_id', 'name']],
        'bell_schedules' => ['uq_bell_schedules_school_name' => ['school_id', 'name']],
        'rooms' => ['uq_rooms_school_name' => ['school_id', 'name']],
        'board_profile_versions' => ['uq_board_profile_version' => ['school_id', 'board_id', 'effective_from']],
        'fee_structure_versions' => ['uq_fee_structure_version' => ['fee_structure_id', 'effective_from']],
        'grade_scale_versions' => ['uq_grade_scale_version' => ['grade_scale_id', 'effective_from']],
        'session_rollovers' => ['uq_session_rollover' => ['from_session_id', 'to_session_id']],
        // Already soft-deleted, but their unique keys still counted removed rows.
        'subjects' => ['uq_subjects_school_code' => ['school_id', 'code']],
        'todos' => [],
        'grade_scales' => [],
        'notices' => [],
        'student_documents' => [],
        'staff_documents' => [],
        'timetables' => [],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $keys) {
            if (! Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, fn (Blueprint $t) => $t->softDeletes());
            }

            if ($keys === []) {
                continue;
            }

            if (! Schema::hasColumn($table, 'alive')) {
                Schema::table($table, fn (Blueprint $t) => $t->unsignedTinyInteger('alive')->nullable()->default(1));
            }

            // Rows already removed (subjects) stop holding their code.
            DB::table($table)->whereNotNull('deleted_at')->whereNotNull('alive')->update(['alive' => null]);

            foreach ($keys as $old => $columns) {
                $new = $old.'_alive';

                if (! $this->hasIndex($table, $new)) {
                    Schema::table($table, fn (Blueprint $t) => $t->unique([...$columns, 'alive'], $new));
                }

                if ($this->hasIndex($table, $old)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropUnique($old));
                }
            }
        }
    }

    public function down(): void
    {
        // Rows removed since cannot all fit back under the old keys; restore
        // from a backup rather than guess which of two "VI"s to keep.
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$name]))->isNotEmpty();
    }
};
