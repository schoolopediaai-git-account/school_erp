<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One month's salary sheet (payroll design §3, §7, §16.1): draft, approved,
 * paid - or reversed when it was wrong (ADR-009). A draft may be rebuilt;
 * from approved on nothing in it changes.
 *
 * `live_month` is year * 100 + month while the run is not reversed and NULL
 * once it is, so a school has one live run per month and any number of
 * reversed ones (a unique key never compares NULLs).
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_runs')) {
            return;
        }

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->date('period_start');
            $table->date('period_end');
            // draft, approved, paid, reversed - PayrollRun::STATUS_*.
            $table->string('status', 10)->default('draft');
            $table->decimal('total_gross', 12, 2)->default(0);
            $table->decimal('total_deductions', 12, 2)->default(0);
            $table->decimal('total_net', 12, 2)->default(0);
            $table->decimal('total_employer_pf', 12, 2)->default(0);
            $table->decimal('total_employer_esi', 12, 2)->default(0);
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('paid_at')->nullable();
            $table->date('paid_on')->nullable();
            $table->foreignId('paid_through_ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reversed_at')->nullable();
            $table->string('reversal_reason', 255)->nullable();
            $table->unsignedInteger('live_month')->nullable()->storedAs("CASE WHEN status <> 'reversed' THEN year * 100 + month END");
            $table->timestamps();

            $table->unique(['school_id', 'live_month'], 'uq_payroll_runs_live_month');
            $table->index(['school_id', 'year', 'month'], 'idx_payroll_runs_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_runs');
    }
};
