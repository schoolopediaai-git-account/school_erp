<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Waive off and concession requests waiting for the principal (owner,
 * 2026-12-07).
 *
 * When somebody other than the principal or super admin gives a student, at
 * Collect fees, a waive off, a typed concession or a late fee waiver that
 * takes the student's relief this session above the counter limit (Fee
 * setup -> Settings), nothing is saved: one row here holds what was asked.
 * The principal approves it (the relief is then posted) or refuses it, with
 * a reason. The payment is taken afterwards, at the counter.
 *
 * Resumable: a half-run leaves the table, and it is not made twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_relief_requests')) {
            return;
        }

        Schema::create('fee_relief_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            // 'collect': a waive off and/or a typed concession on the ticked
            // instalments; 'fine': one instalment's late fee.
            $table->string('kind', 10);
            $table->decimal('waive_amount', 12, 2)->default(0);
            $table->string('waive_reason', 200)->nullable();
            $table->decimal('concession_amount', 12, 2)->default(0);
            $table->string('concession_reason', 200)->nullable();
            // The instalments ticked when asked (collect), or the one whose
            // late fee is waived (fine).
            $table->json('demand_ids')->nullable();
            $table->date('value_date');
            $table->string('status', 10)->default('pending');
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status'], 'idx_fee_relief_status');
            $table->index(['student_id', 'academic_session_id', 'status'], 'idx_fee_relief_student');
            $table->index(['requested_by', 'academic_session_id'], 'idx_fee_relief_requester');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_relief_requests');
    }
};
