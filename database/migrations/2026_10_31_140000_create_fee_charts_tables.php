<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Several fee charts on Fee setup (owner, 2026-10-31: "multiple fees setup
 * ka option do" - junior classes on one chart, senior classes on another).
 *
 * A chart is presentation only - which classes and which heads are drawn
 * together on the class fee chart. Billing never reads it.
 *
 *   - `fee_charts`         the school's charts, in order;
 *   - `fee_chart_classes`  the class a chart holds - a class sits on at most
 *                          one chart, and a class on none belongs to the
 *                          first chart (lowest sort_order, then id);
 *   - `fee_heads.fee_chart_id`  null = the head shows on every chart (an
 *                          admission fee), set = only on that chart.
 *
 * Every school that already has fee heads or fee groups gets one chart,
 * "All classes", so the page looks exactly as before.
 *
 * Additive only, and safe to run again: each step checks first (DDL is not
 * transactional on MySQL/MariaDB).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fee_charts')) {
            Schema::create('fee_charts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('name', 60);
                $table->smallInteger('sort_order')->default(0);
                // 1 while the chart lives, NULL once removed - out of the
                // unique key (SoftDeletesKeepingKeys).
                $table->unsignedTinyInteger('alive')->nullable()->default(1);
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['school_id', 'name', 'alive'], 'uq_fee_charts_name_alive');
                $table->index(['school_id', 'sort_order'], 'idx_fee_charts_order');
            });
        }

        if (! Schema::hasTable('fee_chart_classes')) {
            Schema::create('fee_chart_classes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('fee_chart_id')->constrained('fee_charts')->cascadeOnDelete();
                $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
                $table->timestamps();

                $table->unique('school_class_id', 'uq_fee_chart_classes_class');
            });
        }

        if (! Schema::hasColumn('fee_heads', 'fee_chart_id')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->foreignId('fee_chart_id')->nullable()->after('fee_plan_id')
                    ->constrained('fee_charts')->nullOnDelete();
            });
        }

        // One "All classes" chart for every school already setting fees.
        $schools = DB::table('fee_heads')->select('school_id')
            ->union(DB::table('fee_groups')->select('school_id'))
            ->pluck('school_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        foreach ($schools as $schoolId) {
            $has = DB::table('fee_charts')->where('school_id', $schoolId)->whereNull('deleted_at')->exists();

            if (! $has) {
                DB::table('fee_charts')->insert([
                    'school_id' => $schoolId,
                    'name' => 'All classes',
                    'sort_order' => 1,
                    'alive' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_heads', 'fee_chart_id')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->dropConstrainedForeignId('fee_chart_id');
            });
        }

        Schema::dropIfExists('fee_chart_classes');
        Schema::dropIfExists('fee_charts');
    }
};
