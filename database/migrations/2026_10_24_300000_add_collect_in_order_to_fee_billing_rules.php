<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Collect fees in order" on Fee setup -> Settings (owner, 2026-10-24): fees
 * are taken previous year first, then instalment by instalment - a later
 * instalment cannot be paid while an earlier one is unpaid. On by default,
 * for schools that already have a fee_billing_rules row too (the column
 * default); a school with no row reads the default in FeeBillingRule.
 * Resumable: added only when missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_billing_rules', 'collect_in_order')) {
            return;
        }

        Schema::table('fee_billing_rules', function (Blueprint $table) {
            $table->boolean('collect_in_order')->default(true)->after('mid_year_from');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_billing_rules', 'collect_in_order')) {
            Schema::table('fee_billing_rules', function (Blueprint $table) {
                $table->dropColumn('collect_in_order');
            });
        }
    }
};
