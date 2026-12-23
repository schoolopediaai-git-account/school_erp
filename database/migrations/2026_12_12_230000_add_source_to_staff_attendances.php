<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a staff day came from (manual / location / import / biometric), and
 * the location marks shown on the register: an automatic check-out at the
 * school's end time, and times the phone sent late (no internet).
 *
 * Resumable: each column added only if missing.
 */
return new class extends Migration
{
    private const COLUMNS = ['source', 'check_out_auto', 'check_in_sent_late', 'check_out_sent_late'];

    public function up(): void
    {
        Schema::table('staff_attendances', function (Blueprint $table) {
            if (! Schema::hasColumn('staff_attendances', 'source')) {
                $table->string('source', 12)->default('manual');
            }
            if (! Schema::hasColumn('staff_attendances', 'check_out_auto')) {
                $table->boolean('check_out_auto')->default(false);
            }
            if (! Schema::hasColumn('staff_attendances', 'check_in_sent_late')) {
                $table->boolean('check_in_sent_late')->default(false);
            }
            if (! Schema::hasColumn('staff_attendances', 'check_out_sent_late')) {
                $table->boolean('check_out_sent_late')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('staff_attendances', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                if (Schema::hasColumn('staff_attendances', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
