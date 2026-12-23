<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Instalment refunds (owner, 2026-11-19): on a student's fee record the
 * accountant ticks the instalments to hand back, gives a reason, and may keep
 * part of it - a percentage or a rupee figure. Written only by
 * FeeRefundService.
 *
 * fee_refunds - one per refund, append-only (ADR-009): a wrong one is
 *   cancelled with a reason, never edited or deleted. refund_no comes from
 *   DocumentNumberService (series REFUND, per session): REFUND/2026-27/0001.
 *   mode_code / deposit_ledger_id: how the money went back and from which of
 *   the school's bank accounts (null on cash). deduction_type none · percent ·
 *   amount, deduction_value as typed; gross = fee paid on the ticked
 *   instalments (never the late fee), deduction = what the school keeps,
 *   net = what went back. voucher_id is the Payment voucher in Accounts.
 *
 * fee_refund_lines - the instalments it refunded, each with its share. An
 *   instalment with a live (not cancelled) refund line is closed: it is not
 *   owed again, and its receipts cannot be cancelled.
 *
 * Resumable: each table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fee_refunds')) {
            Schema::create('fee_refunds', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('student_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
                $table->string('refund_no', 40);
                $table->date('refunded_on');
                $table->string('mode_code', 30);
                $table->foreignId('deposit_ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
                $table->string('reference', 100)->nullable();
                $table->string('reason', 300);
                $table->string('deduction_type', 10)->default('none');
                $table->decimal('deduction_value', 12, 2)->default(0);
                $table->decimal('gross_amount', 12, 2);
                $table->decimal('deduction_amount', 12, 2)->default(0);
                $table->decimal('net_amount', 12, 2);
                $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 300)->nullable();
                $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'refund_no'], 'uq_fee_refund_no');
                $table->index(['student_id', 'cancelled_at'], 'idx_fee_refund_student');
                $table->index(['school_id', 'refunded_on'], 'idx_fee_refund_date');
            });
        }

        if (! Schema::hasTable('fee_refund_lines')) {
            Schema::create('fee_refund_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fee_refund_id')->constrained()->cascadeOnDelete();
                $table->foreignId('fee_demand_id')->constrained();
                $table->foreignId('fee_head_id')->nullable()->constrained()->nullOnDelete();
                $table->string('head_name', 120);
                $table->decimal('gross_amount', 12, 2);
                $table->decimal('deduction_amount', 12, 2)->default(0);
                $table->decimal('net_amount', 12, 2);
                $table->timestamps();

                $table->index('fee_demand_id', 'idx_fee_refund_line_demand');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_refund_lines');
        Schema::dropIfExists('fee_refunds');
    }
};
