<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What has come back of a staff advance (payroll design §8, M16-11).
 * Append-only (ADR-009): a row is never changed or deleted.
 *
 *   payroll   an instalment cut on a salary sheet; written when the sheet is
 *             approved, with the sheet's line and month.
 *   cash      the rest repaid in cash or to the bank, closing it early;
 *             carries its own voucher.
 *   reversal  the mirror of a payroll row (amount negated, reversal_of_id
 *             set) when its sheet is reversed.
 *
 * The balance of an advance is its amount less the sum of these.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_advance_recoveries')) {
            return;
        }

        Schema::create('staff_advance_recoveries', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('advance_id')->constrained('staff_advances')->restrictOnDelete();
            // payroll, cash, reversal - StaffAdvanceRecovery::KIND_*.
            $table->string('kind', 10);
            $table->foreignId('payroll_line_id')->nullable()->constrained('payroll_lines')->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->date('recovered_on');
            // Negative only on a reversal row.
            $table->decimal('amount', 12, 2);
            $table->foreignId('through_ledger_id')->nullable()->constrained('ledgers')->restrictOnDelete();
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->foreignId('reversal_of_id')->nullable()->unique('uq_staff_advance_recoveries_reversal')->constrained('staff_advance_recoveries')->restrictOnDelete();
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['advance_id', 'year', 'month'], 'idx_staff_advance_recoveries_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_advance_recoveries');
    }
};
