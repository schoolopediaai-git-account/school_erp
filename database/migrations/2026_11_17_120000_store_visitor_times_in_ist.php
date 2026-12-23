<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Visitor in / out times move from UTC to the school's clock (IST), like
 * every other time in the app - nothing is kept in UTC (owner, 2026-11-17).
 *
 * Every row so far was written in UTC (the UtcDateTime cast), so each time
 * moves forward 5 h 30 min: 05:00 stored becomes 10:30, which is when the
 * visitor came. visited_on was already the school's date and is left alone.
 *
 * Runs once, as every migration does; live gets the same through
 * database/sql/visitor-times-ist-2026-11-17.sql, which marks this migration
 * as run so the two never both move the times.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('visitors')) {
            return;
        }

        DB::statement('UPDATE visitors SET in_at = DATE_ADD(in_at, INTERVAL 330 MINUTE), out_at = DATE_ADD(out_at, INTERVAL 330 MINUTE)');
    }

    public function down(): void
    {
        if (! Schema::hasTable('visitors')) {
            return;
        }

        DB::statement('UPDATE visitors SET in_at = DATE_SUB(in_at, INTERVAL 330 MINUTE), out_at = DATE_SUB(out_at, INTERVAL 330 MINUTE)');
    }
};
