<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LWTC - students who left without a TC (owner, 2026-10-24).
 *
 * A student who took admission but neither pays nor attends is tagged LWTC:
 * their status becomes LWTC (lookups student_status, maps_to LWTC) and their
 * enrolment stops being ACTIVE, so they leave every register, roll and marks
 * list. Written only by LwtcService.
 *
 * lwtc_students - one row per student per school, ever. Marking a student who
 *   was made active again reopens the same row (reactivated_* back to null).
 *   due_amount is typed by hand (cash basis: entering it posts nothing).
 *   previous_status_id / enrollment_id / previous_enrollment_status are what
 *   "Make active again" puts back.
 *
 * lwtc_receipts - every amount received, append-only (ADR-009): a wrong one is
 *   cancelled with a reason, never edited or deleted. receipt_no comes from
 *   DocumentNumberService (series LWTC, per session): LWTC/2026-27/0001.
 *   received_at is the school's wall-clock time as typed. voucher_id is the
 *   Receipt voucher it posted to Accounts.
 *
 * Resumable: each table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lwtc_students')) {
            Schema::create('lwtc_students', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
                $table->date('marked_on');
                $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('previous_status_id')->nullable()->constrained('lookups')->nullOnDelete();
                // The enrolment taken off the rolls, and its status before.
                $table->foreignId('enrollment_id')->nullable()->constrained('enrollments')->nullOnDelete();
                $table->string('previous_enrollment_status', 20)->nullable();
                $table->decimal('due_amount', 12, 2)->default(0);
                $table->text('note')->nullable();
                $table->dateTime('reactivated_at')->nullable();
                $table->foreignId('reactivated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'student_id'], 'uq_lwtc_student');
                $table->index(['school_id', 'reactivated_at'], 'idx_lwtc_open');
            });
        }

        if (! Schema::hasTable('lwtc_receipts')) {
            Schema::create('lwtc_receipts', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('lwtc_student_id')->constrained('lwtc_students')->cascadeOnDelete();
                $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
                // The session whose series the number came from.
                $table->foreignId('academic_session_id')->nullable()->constrained('academic_sessions')->nullOnDelete();
                $table->string('receipt_no', 40);
                $table->dateTime('received_at');
                $table->decimal('amount', 12, 2);
                $table->string('mode_code', 30);
                $table->foreignId('deposit_ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
                $table->string('reference', 100)->nullable();
                $table->string('note', 500)->nullable();
                $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 300)->nullable();
                $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'receipt_no'], 'uq_lwtc_receipt_no');
                $table->index(['lwtc_student_id', 'cancelled_at'], 'idx_lwtc_receipt_student');
                $table->index(['school_id', 'received_at'], 'idx_lwtc_receipt_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lwtc_receipts');
        Schema::dropIfExists('lwtc_students');
    }
};
