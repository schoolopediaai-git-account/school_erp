<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an RTE fee moved to the government claim is posted to the books as
 * Dr RTE Receivable - Govt / Cr RTE Fee Income (design §5.10).
 *
 * On by default, cash basis included: the claim is two or three years' money
 * and a cash-basis Balance Sheet would otherwise not show it at all. Whether a
 * client may switch it off is open question 9 of §10; this is the switch, with
 * no screen yet.
 *
 * Resumable: added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('account_settings', 'post_rte_receivable')) {
            return;
        }

        Schema::table('account_settings', function (Blueprint $table) {
            $table->boolean('post_rte_receivable')->default(true);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('account_settings', 'post_rte_receivable')) {
            return;
        }

        Schema::table('account_settings', function (Blueprint $table) {
            $table->dropColumn('post_rte_receivable');
        });
    }
};
