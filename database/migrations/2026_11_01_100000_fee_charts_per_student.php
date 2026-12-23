<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A fee chart per student (owner, 2026-11-01: "class I main kisi student ko
 * ek chart type ka fees assign kar pau and kuch student ko dusre type ka").
 *
 * A class can now sit on several fee charts. The one it was on first is its
 * main chart; the others are extra charts for that class, each with its own
 * fee group(s). Each student of the class follows one of them per session.
 *
 *   - `fee_chart_classes.is_main`  1 = the class's main chart, NULL = an extra
 *                          chart. Unique per (chart, class), and only one main
 *                          per class (NULLs repeat in a unique key);
 *   - `fee_groups.fee_chart_id`    NULL = the group belongs to its class's main
 *                          chart (every group made before today), set = to
 *                          that chart;
 *   - `enrollments.fee_chart_id`   NULL = the student follows the class's main
 *                          chart, set = that chart.
 *
 * A school with one chart per class behaves exactly as before: every row
 * already there means "main".
 *
 * Additive only, and safe to run again: each step checks first (DDL is not
 * transactional on MySQL/MariaDB). The new unique keys go on before the old
 * one comes off, so the foreign key on school_class_id always has an index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fee_chart_classes', 'is_main')) {
            Schema::table('fee_chart_classes', function (Blueprint $table) {
                $table->unsignedTinyInteger('is_main')->nullable()->default(1)->after('school_class_id');
            });
        }

        if (! $this->hasIndex('fee_chart_classes', 'uq_fee_chart_classes_pair')) {
            Schema::table('fee_chart_classes', function (Blueprint $table) {
                $table->unique(['fee_chart_id', 'school_class_id'], 'uq_fee_chart_classes_pair');
            });
        }

        if (! $this->hasIndex('fee_chart_classes', 'uq_fee_chart_classes_main')) {
            Schema::table('fee_chart_classes', function (Blueprint $table) {
                $table->unique(['school_class_id', 'is_main'], 'uq_fee_chart_classes_main');
            });
        }

        if ($this->hasIndex('fee_chart_classes', 'uq_fee_chart_classes_class')) {
            Schema::table('fee_chart_classes', function (Blueprint $table) {
                $table->dropUnique('uq_fee_chart_classes_class');
            });
        }

        if (! Schema::hasColumn('fee_groups', 'fee_chart_id')) {
            Schema::table('fee_groups', function (Blueprint $table) {
                $table->foreignId('fee_chart_id')->nullable()->after('school_id')
                    ->constrained('fee_charts')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('enrollments', 'fee_chart_id')) {
            Schema::table('enrollments', function (Blueprint $table) {
                $table->foreignId('fee_chart_id')->nullable()->after('section_id')
                    ->constrained('fee_charts')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('enrollments', 'fee_chart_id')) {
            Schema::table('enrollments', function (Blueprint $table) {
                $table->dropConstrainedForeignId('fee_chart_id');
            });
        }

        if (Schema::hasColumn('fee_groups', 'fee_chart_id')) {
            Schema::table('fee_groups', function (Blueprint $table) {
                $table->dropConstrainedForeignId('fee_chart_id');
            });
        }

        // Back to one chart per class: the extra rows go, the main ones stay.
        if (Schema::hasColumn('fee_chart_classes', 'is_main')) {
            DB::table('fee_chart_classes')->whereNull('is_main')->delete();

            if (! $this->hasIndex('fee_chart_classes', 'uq_fee_chart_classes_class')) {
                Schema::table('fee_chart_classes', function (Blueprint $table) {
                    $table->unique('school_class_id', 'uq_fee_chart_classes_class');
                });
            }

            foreach (['uq_fee_chart_classes_main', 'uq_fee_chart_classes_pair'] as $index) {
                if ($this->hasIndex('fee_chart_classes', $index)) {
                    Schema::table('fee_chart_classes', fn (Blueprint $table) => $table->dropUnique($index));
                }
            }

            Schema::table('fee_chart_classes', function (Blueprint $table) {
                $table->dropColumn('is_main');
            });
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $i) => $i['name'] === $index);
    }
};
