<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance by location follows the school timings only (2026-12-15): ins
 * count from midnight to school end, outs all day, so the two "minutes
 * before / after" settings are gone. Resumable: each column is dropped only
 * when it is still there.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['window_before_minutes', 'window_after_minutes'] as $column) {
            if (Schema::hasColumn('staff_location_settings', $column)) {
                Schema::table('staff_location_settings', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    public function down(): void
    {
        Schema::table('staff_location_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('staff_location_settings', 'window_before_minutes')) {
                $table->unsignedInteger('window_before_minutes')->default(120)->after('out_after_minutes');
            }
            if (! Schema::hasColumn('staff_location_settings', 'window_after_minutes')) {
                $table->unsignedInteger('window_after_minutes')->default(180)->after('window_before_minutes');
            }
        });
    }
};
