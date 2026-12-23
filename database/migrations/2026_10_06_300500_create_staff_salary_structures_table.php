<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A staff member's salary, as a version that applies from a date (payroll
 * design §4.4, §4.5, §16.1; ADR-011). A raise is a new row, never an edit of
 * the old one, so September's payslip regenerates as September's forever.
 *
 * `gross` is the stated gross: what `percent_of_gross` earnings are a percent
 * of, and otherwise a snapshot of the full monthly gross.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_salary_structures')) {
            return;
        }

        Schema::create('staff_salary_structures', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('salary_templates')->nullOnDelete();
            $table->date('effective_from');
            $table->decimal('gross', 12, 2)->default(0);
            // Cut salary for approved absent, LWP and half days (a principal: off).
            $table->boolean('attendance_deduction')->default(true);
            $table->boolean('pf_applicable')->default(false);
            $table->boolean('esi_applicable')->default(false);
            $table->boolean('pt_applicable')->default(false);
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['staff_id', 'effective_from'], 'uq_staff_salary_structures_from');
            $table->index(['school_id', 'effective_from'], 'idx_staff_salary_structures_school');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_salary_structures');
    }
};
