<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Concession limit at the counter" on Fee setup -> Settings (owner,
 * 2026-11-26): how much concession one student may be given at the counter
 * this session without the principal's permission. Set by whoever can
 * approve concessions (admin and principal). 5000 by default - the figure
 * that was fixed in FeeRules until now - for schools that already have a
 * fee_billing_rules row too (the column default).
 * Resumable: added only when missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_billing_rules', 'counter_concession_limit')) {
            return;
        }

        Schema::table('fee_billing_rules', function (Blueprint $table) {
            $table->decimal('counter_concession_limit', 12, 2)->default(5000)->after('collect_in_order');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_billing_rules', 'counter_concession_limit')) {
            Schema::table('fee_billing_rules', function (Blueprint $table) {
                $table->dropColumn('counter_concession_limit');
            });
        }
    }
};
