<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which of an RTE student's instalments the government pays (design §5.10,
 * owner 2026-10-06: ticked per instalment on Collect fees, so a school can
 * cover some months and not others).
 *
 * A row is a tick on one bill line (fee_demand). It holds no money: the fee
 * ledger's rte_transfer entries follow the ticks (RteService). Kept apart
 * from the transfers because a ticked line can carry no transfer at all -
 * when the government's rate per child is already used up, the whole line
 * is the school's shortfall.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_rte_demands')) {
            return;
        }

        Schema::create('student_rte_demands', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_demand_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('fee_demand_id', 'uq_student_rte_demands_demand');
            $table->index(['school_id', 'academic_session_id', 'student_id'], 'idx_student_rte_demands_student');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_rte_demands');
    }
};
