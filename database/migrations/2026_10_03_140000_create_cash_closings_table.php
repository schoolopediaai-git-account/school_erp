<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Daily cash closing (M10-21, plan §5.3): at the end of a day the cashier
 * counts the cash or petty cash and the books say what it should be.
 *
 * `expected_amount` is the ledger's balance as of that date when the count
 * was saved, frozen here so the closing reads the same forever. A difference
 * is posted as a journal (`voucher_id`), never typed into a balance.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cash_closings')) {
            Schema::create('cash_closings', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                // The cash or petty cash ledger counted.
                $table->foreignId('ledger_id')->constrained('ledgers');
                $table->date('closing_date');
                $table->decimal('expected_amount', 12, 2);
                $table->decimal('counted_amount', 12, 2);
                // counted - expected: negative is a shortage, positive an excess.
                $table->decimal('difference_amount', 12, 2);
                // Note or coin => how many, when counted that way.
                $table->json('denominations')->nullable();
                $table->string('reason', 300)->nullable();
                // The journal that booked the difference.
                $table->foreignId('voucher_id')->nullable()->constrained('vouchers');
                $table->foreignId('created_by')->nullable()->constrained('users');
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                $table->unique(['school_id', 'ledger_id', 'closing_date'], 'uq_cash_closings_day');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'cash_closings')
            ->where('CONSTRAINT_NAME', 'chk_cash_closing_counted')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE cash_closings ADD CONSTRAINT chk_cash_closing_counted CHECK (counted_amount >= 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_closings');
    }
};
