<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expenses the school pays every month - rent, internet, AMC (M10-28). A
 * template, not an entry: on its day the bell reminds whoever enters
 * expenses, and "Post now" makes the payment voucher.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('recurring_expenses')) {
            Schema::create('recurring_expenses', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('ledger_id')->constrained('ledgers');
                $table->foreignId('through_ledger_id')->constrained('ledgers');
                $table->decimal('amount', 12, 2);
                $table->unsignedTinyInteger('day_of_month');
                $table->string('narration', 200);
                $table->string('party', 120)->nullable();
                $table->boolean('is_active')->default(true);
                $table->date('last_posted_on')->nullable();
                // The bell rings once a day per template, however often the command runs.
                $table->date('last_notified_on')->nullable();
                $table->timestamps();

                $table->index(['school_id', 'is_active'], 'idx_recurring_active');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'recurring_expenses')
            ->where('CONSTRAINT_NAME', 'chk_recurring_day')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE recurring_expenses ADD CONSTRAINT chk_recurring_day CHECK (day_of_month BETWEEN 1 AND 31 AND amount > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_expenses');
    }
};
