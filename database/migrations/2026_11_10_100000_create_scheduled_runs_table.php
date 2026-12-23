<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which daily task ran on which day (docs/design/web-scheduler-plan.md §4).
 *
 * The live host has no cron, so the daily tasks run from web requests
 * (WebScheduleRunner); a host with cron runs them from `schedule:run`. The
 * unique (name, ran_on) is what makes each run once a day whichever of the
 * two gets there first.
 *
 * Additive only, and safe to run again. The live server gets the same table
 * from docs/design/web-scheduler-update.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('scheduled_runs')) {
            Schema::create('scheduled_runs', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->string('name', 60);
                $table->date('ran_on');
                $table->dateTime('started_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->string('status', 10)->default('queued');
                $table->string('message', 1000)->nullable();
                $table->timestamps();

                $table->unique(['name', 'ran_on'], 'uq_scheduled_runs_name_day');
                $table->index('ran_on', 'ix_scheduled_runs_ran_on');
            });
        }

        $hasCheck = DB::selectOne(
            "SELECT COUNT(*) AS n FROM information_schema.table_constraints
             WHERE table_schema = DATABASE() AND table_name = 'scheduled_runs' AND constraint_name = 'chk_scheduled_runs_status'"
        );

        if ((int) ($hasCheck->n ?? 0) === 0) {
            DB::statement("ALTER TABLE scheduled_runs ADD CONSTRAINT chk_scheduled_runs_status CHECK (status IN ('queued', 'done', 'failed'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_runs');
    }
};
