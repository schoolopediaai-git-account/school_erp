<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The accounts company a store entry posts in (multi-company plan §5.5).
 * Null: the default company - every entry made before multi-company, and
 * every entry of a school with one company. StockService fills it: picked
 * on Stock in / Stock out, the order's on goods against an order, the
 * student's on a sale or a student's return, the vendor's on a return to a
 * vendor, the original's on a correction.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('stock_entries', 'account_company_id')) {
            return;
        }

        Schema::table('stock_entries', function (Blueprint $t) {
            $t->foreignId('account_company_id')->nullable()->constrained('account_companies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('stock_entries', 'account_company_id')) {
            Schema::table('stock_entries', function (Blueprint $t) {
                $t->dropConstrainedForeignId('account_company_id');
            });
        }
    }
};
