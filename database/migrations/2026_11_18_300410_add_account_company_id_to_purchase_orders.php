<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The accounts company an order to a shop is placed for (multi-company plan
 * §5.5). Null: the default company. The vendor is one of that company's
 * ledgers, and the goods that come against the order post there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('purchase_orders', 'account_company_id')) {
            return;
        }

        Schema::table('purchase_orders', function (Blueprint $t) {
            $t->foreignId('account_company_id')->nullable()->constrained('account_companies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchase_orders', 'account_company_id')) {
            Schema::table('purchase_orders', function (Blueprint $t) {
                $t->dropConstrainedForeignId('account_company_id');
            });
        }
    }
};
