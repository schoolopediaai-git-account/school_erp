<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The year's budget (M10-32): one amount per income or expense ledger per
 * financial year. Not a book of account - a target the actuals are read
 * against, so a figure may be changed while the year is open.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('budgets')) {
            return;
        }

        Schema::create('budgets', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years');
            $table->foreignId('ledger_id')->constrained('ledgers');
            $table->decimal('amount', 12, 2);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'financial_year_id', 'ledger_id'], 'uq_budgets_year_ledger');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budgets');
    }
};
