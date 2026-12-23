<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a member of staff left - resigned, retired or terminated (owner,
 * 2026-12-12). Written with the status and the date of leaving on the Staff
 * left box; cleared when they come back on the roll.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('staff', 'leaving_reason')) {
            Schema::table('staff', function (Blueprint $table) {
                $table->string('leaving_reason', 500)->nullable()->after('left_on');
            });
        }
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropColumn('leaving_reason');
        });
    }
};
