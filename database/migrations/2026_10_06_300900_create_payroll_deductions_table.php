<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A proposed salary cut for one staff member on one day - absent, half day,
 * LWP, paid leave beyond the year's balance, lates - and the principal's
 * decision on it (payroll design §5.4, §16.1). Nothing is cut until the
 * decision is `deduct`.
 *
 * When attendance changes after the proposal, the row is superseded
 * (`superseded_at`) and a fresh pending one takes its place, so every
 * decision ever made stays on the record. `live` is 1 for the row that counts
 * and NULL once superseded, which keeps one live row per staff, day and
 * reason (a unique key never compares NULLs).
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_deductions')) {
            return;
        }

        Schema::create('payroll_deductions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->date('date');
            // absent, half_day, lwp, over_balance, late - PayrollDeduction::REASON_*.
            $table->string('reason', 15);
            $table->decimal('days', 3, 1);
            // pending, deduct, waive, convert - PayrollDeduction::STATUS_*.
            $table->string('status', 10)->default('pending');
            $table->foreignId('leave_type_id')->nullable()->constrained('leave_types')->nullOnDelete();
            // The leave "convert" made.
            $table->foreignId('leave_request_id')->nullable()->constrained('leave_requests')->nullOnDelete();
            $table->string('decision_note', 255)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->dateTime('superseded_at')->nullable();
            $table->unsignedTinyInteger('live')->nullable()->storedAs('CASE WHEN superseded_at IS NULL THEN 1 END');
            $table->timestamps();

            $table->unique(['staff_id', 'date', 'reason', 'live'], 'uq_payroll_deductions_live');
            $table->index(['school_id', 'date', 'status'], 'idx_payroll_deductions_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_deductions');
    }
};
