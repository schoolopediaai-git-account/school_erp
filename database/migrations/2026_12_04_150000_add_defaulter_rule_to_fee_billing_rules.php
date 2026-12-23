<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "When does a student show as a defaulter" on Fee setup -> Settings (owner,
 * 2026-12-04): a number of days after the due date (0 - the day after the
 * due date - is how it always worked, and stays the default), or after a day
 * of the due month ("every month after the 20th").
 * Resumable: added only when missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_billing_rules', 'defaulter_rule')) {
            return;
        }

        Schema::table('fee_billing_rules', function (Blueprint $table) {
            $table->string('defaulter_rule', 12)->default('DAYS')->after('counter_concession_limit');
            $table->unsignedSmallInteger('defaulter_days')->default(0)->after('defaulter_rule');
            $table->unsignedTinyInteger('defaulter_month_day')->default(20)->after('defaulter_days');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_billing_rules', 'defaulter_rule')) {
            Schema::table('fee_billing_rules', function (Blueprint $table) {
                $table->dropColumn(['defaulter_rule', 'defaulter_days', 'defaulter_month_day']);
            });
        }
    }
};
