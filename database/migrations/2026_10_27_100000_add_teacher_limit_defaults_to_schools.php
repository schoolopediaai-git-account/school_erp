<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A teacher's limits for the timetable - periods a day, a week, in a row -
 * for every teacher without limits of their own, the school's to set on
 * School details (owner, 2026-10-27: "32 periods ... school setup main
 * manage ka option do"). The defaults are the numbers the module shipped
 * with (TeacherLimit::DEFAULTS).
 *
 * Resumable: each column is added only if missing.
 */
return new class extends Migration
{
    private const COLUMNS = ['teacher_max_per_day' => 7, 'teacher_max_per_week' => 32, 'teacher_max_in_a_row' => 4];

    public function up(): void
    {
        $after = 'class_teacher_limit';

        foreach (self::COLUMNS as $column => $default) {
            if (! Schema::hasColumn('schools', $column)) {
                Schema::table('schools', function (Blueprint $table) use ($column, $default, $after) {
                    $table->unsignedTinyInteger($column)->default($default)->after($after);
                });
            }

            $after = $column;
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $column) {
            if (Schema::hasColumn('schools', $column)) {
                Schema::table('schools', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
