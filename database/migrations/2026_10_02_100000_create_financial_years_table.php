<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The accounts year (ADR-022, M10-13): 1 April to 31 March, always.
 *
 * Accounts are scoped by financial year, not by academic session - a session's
 * dates are the school's to choose, the financial year's are the law's. A row
 * is made the first time a voucher is dated inside it (FinancialYearService::
 * forDate), so there is no setup screen.
 *
 * Guarded so a run that stopped half way can be run again (MariaDB cannot
 * roll DDL back).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('financial_years')) {
            Schema::create('financial_years', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                // "2026-27"
                $table->string('name', 9);
                $table->date('starts_on');
                $table->date('ends_on');
                // open · closed. Closed after audit; it can be reopened.
                $table->string('status', 10)->default('open');
                $table->dateTime('closed_at', 3)->nullable();
                $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'starts_on'], 'uq_financial_year');
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'financial_years')
            ->where('CONSTRAINT_NAME', 'chk_financial_year_status')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE financial_years ADD CONSTRAINT chk_financial_year_status CHECK (status IN ('open', 'closed'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_years');
    }
};
