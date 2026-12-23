<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One staff member's row on a month's sheet (payroll design §5, §16.1): the
 * days, the cuts, gross and net. Name, code and designation are snapshots, so
 * the payslip reads the same after the staff record changes.
 *
 * Days are decimals for the half days. `eligible_days` is the month clipped
 * to joined_on and left_on; `lop_days` the cuts the principal approved;
 * `pending_days` those still awaiting a decision - shown, never cut.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_lines')) {
            return;
        }

        Schema::create('payroll_lines', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->foreignId('structure_id')->constrained('staff_salary_structures')->restrictOnDelete();
            $table->boolean('is_teaching')->default(false);
            $table->string('staff_name', 160);
            $table->string('employee_code', 40)->nullable();
            $table->string('designation', 80)->nullable();
            $table->decimal('days_in_month', 4, 1);
            $table->decimal('eligible_days', 4, 1);
            $table->decimal('lop_days', 4, 1)->default(0);
            $table->decimal('pending_days', 4, 1)->default(0);
            $table->decimal('payable_days', 4, 1);
            $table->decimal('gross_full', 12, 2)->default(0);
            $table->decimal('gross_earned', 12, 2)->default(0);
            $table->decimal('total_deductions', 12, 2)->default(0);
            $table->decimal('net', 12, 2)->default(0);
            $table->decimal('employer_pf', 12, 2)->default(0);
            $table->decimal('employer_esi', 12, 2)->default(0);
            $table->string('payslip_no', 40)->nullable();
            $table->string('remarks', 255)->nullable();
            $table->timestamps();

            $table->unique(['run_id', 'staff_id'], 'uq_payroll_lines_staff');
            $table->unique(['school_id', 'payslip_no'], 'uq_payroll_lines_payslip');
            $table->index(['staff_id'], 'idx_payroll_lines_staff');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_lines');
    }
};
