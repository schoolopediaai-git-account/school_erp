<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Speed (owner, 2026-12-04: no page over a second). The "waiting for
 * approval" counts on the Accounts pages and the dashboard ask for one
 * company's vouchers in one status; with no index on that they read the whole
 * vouchers table (36,000 rows on Sophia, 20 ms a count). This one answers them
 * from the index, and today's posted count (Gateway) too.
 */
return new class extends Migration
{
    private const NAME = 'idx_vouchers_company_status';

    public function up(): void
    {
        if (Schema::hasIndex('vouchers', self::NAME)) {
            return;
        }

        Schema::table('vouchers', function (Blueprint $table) {
            $table->index(['company_id', 'status', 'voucher_date'], self::NAME);
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('vouchers', self::NAME)) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->dropIndex(self::NAME);
            });
        }
    }
};
