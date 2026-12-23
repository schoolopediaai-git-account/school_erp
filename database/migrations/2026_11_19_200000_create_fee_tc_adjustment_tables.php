<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fees adjusted on TC (owner, 2026-11-19): a student took a TC without paying
 * what was due. On Collect fees the school ticks those dues and presses "TC
 * taken": they are closed - nothing is owed on them any more - and this keeps
 * what the student was assigned at the start and what it came to after the
 * TC. Written only by FeeTcAdjustmentService.
 *
 * fee_tc_adjustments - one per "TC taken". The figures are the session's, as
 *   they stood just before: assigned (every instalment's amount),
 *   concession (concessions and waivers before it), paid, adjusted_fee and
 *   adjusted_fine (the ticked dues closed: the fee part and the late fee),
 *   after_tc (assigned less adjusted_fee). transfer_certificate_id is the
 *   student's issued TC when there is one - the TC may also have been given
 *   on paper. undone_*: Undo brought the dues back; the row stays.
 *
 * fee_tc_adjustment_lines - the instalments it closed. waiver_entry_id is the
 *   fee ledger waiver (reference_type tc_adjustment) that closed it; null
 *   when the line owed only a late fee not yet charged.
 *
 * Resumable: each table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fee_tc_adjustments')) {
            Schema::create('fee_tc_adjustments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('student_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('transfer_certificate_id')->nullable()->constrained()->nullOnDelete();
                $table->date('adjusted_on');
                $table->string('reason', 300);
                $table->decimal('assigned_amount', 12, 2)->default(0);
                $table->decimal('concession_amount', 12, 2)->default(0);
                $table->decimal('paid_amount', 12, 2)->default(0);
                $table->decimal('adjusted_fee', 12, 2)->default(0);
                $table->decimal('adjusted_fine', 12, 2)->default(0);
                $table->decimal('after_tc_amount', 12, 2)->default(0);
                $table->foreignId('adjusted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('undone_at')->nullable();
                $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('undo_reason', 300)->nullable();
                $table->timestamps();

                $table->index(['student_id', 'undone_at'], 'idx_fee_tc_student');
                $table->index(['school_id', 'academic_session_id', 'adjusted_on'], 'idx_fee_tc_date');
            });
        }

        if (! Schema::hasTable('fee_tc_adjustment_lines')) {
            Schema::create('fee_tc_adjustment_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fee_tc_adjustment_id')->constrained()->cascadeOnDelete();
                $table->foreignId('fee_demand_id')->constrained();
                $table->string('head_name', 120);
                $table->decimal('gross_amount', 12, 2)->default(0);
                $table->decimal('paid_amount', 12, 2)->default(0);
                $table->decimal('adjusted_fee', 12, 2)->default(0);
                $table->decimal('adjusted_fine', 12, 2)->default(0);
                $table->foreignId('waiver_entry_id')->nullable()->constrained('fee_ledger_entries')->nullOnDelete();
                $table->timestamps();

                $table->index('fee_demand_id', 'idx_fee_tc_line_demand');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_tc_adjustment_lines');
        Schema::dropIfExists('fee_tc_adjustments');
    }
};
