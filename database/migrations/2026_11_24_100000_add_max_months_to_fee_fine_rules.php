<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A late fee that grows each month (owner, 2026-11-24: "har month 100 rupees
 * karke add hoga ... ek input vi dena hai ke kitne month tak fine add hote
 * rehega"). Mode PER_MONTH_STEP: the amount for the 1st month late, twice it
 * in the 2nd, three times in the 3rd - and it stops growing after this many
 * months. Null = it keeps growing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'max_months')) {
            return;
        }

        Schema::table('fee_fine_rules', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_months')->nullable()->after('percent');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'max_months')) {
            Schema::table('fee_fine_rules', function (Blueprint $table) {
                $table->dropColumn('max_months');
            });
        }
    }
};
