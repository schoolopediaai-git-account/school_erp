<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much of a session's received RTE money is adjusted to each student
 * (docs/design/rte-claim-received-plan.md §3).
 *
 * The government pays a session's claim as one sum; the accountant then
 * adjusts that money to students on Student fees -> RTE claims, so the page
 * can say which students are fully paid for, part paid and pending. One row
 * per student per session holds the amount adjusted so far. It moves no
 * money and posts nothing to Accounts - the money itself is the Receipt the
 * accountant entered in Accounts.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rte_claim_adjustments')) {
            return;
        }

        Schema::create('rte_claim_adjustments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'academic_session_id', 'student_id'], 'uq_rte_claim_adjustments_student');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rte_claim_adjustments');
    }
};
