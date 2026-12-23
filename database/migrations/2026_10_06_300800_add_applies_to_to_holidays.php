<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a holiday is for: students, staff or both (payroll design §5.3). A day
 * that is a staff holiday is never a salary cut. Every existing holiday
 * becomes `both`, so nothing behaves differently until a school says so.
 *
 * Resumable: added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('holidays', 'applies_to')) {
            return;
        }

        Schema::table('holidays', function (Blueprint $table) {
            // students, staff, both - Holiday::APPLIES_*.
            $table->string('applies_to', 10)->default('both')->after('name');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('holidays', 'applies_to')) {
            Schema::table('holidays', fn (Blueprint $table) => $table->dropColumn('applies_to'));
        }
    }
};
