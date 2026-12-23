<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per school (M10-13): how the books are kept and the limits that
 * decide who may post what. Made on first read with these defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('account_settings')) {
            Schema::create('account_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->unique()->constrained()->cascadeOnDelete();
                // cash · accrual. Cash: income is booked when the money comes in.
                $table->string('basis', 10)->default('cash');
                // An expense above this waits for accounts.approve (M10-24).
                $table->decimal('approval_limit_amount', 12, 2)->default(10000);
                // The most a clerk (accounts.entry only) may pay out in one voucher.
                $table->decimal('cashier_limit_amount', 12, 2)->default(2000);
                $table->decimal('petty_cash_float_amount', 12, 2)->default(5000);
                // The first day of the books in this ERP; set by the opening
                // balances journal (M10-16).
                $table->date('go_live_on')->nullable();
                $table->timestamps();
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'account_settings')
            ->where('CONSTRAINT_NAME', 'chk_account_settings_basis')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE account_settings ADD CONSTRAINT chk_account_settings_basis CHECK (basis IN ('cash', 'accrual'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_settings');
    }
};
