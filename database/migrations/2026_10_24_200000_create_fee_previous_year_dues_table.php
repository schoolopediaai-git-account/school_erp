<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Previous year pending fees (owner, 2026-10-24).
 *
 * What a student still owes from an earlier year, put on this year's fees as
 * one line so it is collected at Collect fees like any other - a fee receipt,
 * and an RV crediting the ledger "Previous year fees" (previous_year_fees).
 * Written only by PreviousYearDuesService.
 *
 * One row per line added. The money is not here: the line is a FeeDemand on
 * the system head previous_year_dues (fee_demand_id), with its charge in the
 * fee ledger, and what is paid or owed is read from the ledger (ADR-009).
 *
 *   for_year        the year it is for, as the user named it: the previous
 *                   session's name, or free text ("2025-26") for a year before
 *                   this ERP.
 *   from_session_id the previous session in this ERP the amount came from,
 *                   when there is one.
 *   carried_amount  what was brought forward from that session's unpaid
 *                   lines: each got a carry_forward entry (reference_type
 *                   previous_year_due, reference_id = this row) closing it,
 *                   and the status CARRIED. 0 when nothing was carried.
 *   removed_*       the line was taken off before anything was paid on it:
 *                   its demand is cancelled and the carry undone.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_previous_year_dues')) {
            return;
        }

        Schema::create('fee_previous_year_dues', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('fee_demand_id')->nullable()->unique()->constrained('fee_demands')->nullOnDelete();
            $table->string('for_year', 40);
            $table->foreignId('from_session_id')->nullable()->constrained('academic_sessions')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->decimal('carried_amount', 12, 2)->default(0);
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('removed_reason', 300)->nullable();
            $table->timestamps();

            $table->index(['school_id', 'student_id', 'academic_session_id'], 'idx_prev_dues_student');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_previous_year_dues');
    }
};
