<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a student owes, and every rupee that moved against it (M08-03, ADR-009).
 *
 *   - `fee_assignments`     a student put on a price list for a session. The
 *                           version is named here and never changes, which is
 *                           what makes a reprint of last month's receipt agree
 *                           with the original (ADR-011).
 *   - `fee_demands`         one head, one instalment, one due date, one
 *                           student. The thing a payment is allocated against,
 *                           the thing that ages, the thing that carries
 *                           forward. It holds no money of its own - its
 *                           balance is the sum of the ledger entries pointing
 *                           at it.
 *   - `fee_ledger_entries`  append-only. Every charge, concession, fine,
 *                           payment, waiver, adjustment, refund and reversal.
 *
 * **One sign convention, everywhere: positive means the student owes more.**
 * charge, fine, refund and carry_forward are positive; payment, concession and
 * waiver are negative; adjustment is either. A balance is therefore a SUM and
 * never a subtraction chain, which is the only reason every report in this
 * module can be made to agree with every other one.
 *
 * Nothing in here is ever UPDATEd or DELETEd. A mistake is corrected by
 * posting its negation with `reversal_of_id` set (M08-04 enforces this in the
 * model, and production grants enforce it in the database).
 *
 * `fee_demands.status` is deliberately **lifecycle only** - open, cancelled,
 * carried forward, written off. Whether it is *paid* is not stored anywhere,
 * because a stored "paid" flag and a ledger that says otherwise is how a fee
 * module starts lying. Paid is `balance == 0`, derived, cached in M08-05.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('enrollment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('fee_structure_version_id')->constrained();
            // AUTO: matched by scope when the student was admitted or promoted.
            // MANUAL: somebody overrode that, and `note` says why.
            $table->string('source', 10)->default('AUTO');
            // ACTIVE · CANCELLED. Cancelling reverses its charges; the row
            // stays, because it happened.
            $table->string('status', 10)->default('ACTIVE');
            $table->string('note', 200)->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['student_id', 'academic_session_id', 'fee_structure_version_id'],
                'uq_fee_assignment',
            );
            $table->index(['school_id', 'academic_session_id', 'status'], 'idx_fee_assignments_live');
        });

        Schema::create('fee_demands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_head_id')->constrained();
            $table->unsignedTinyInteger('instalment_seq');
            $table->foreignId('fee_plan_instalment_id')->nullable()->constrained()->nullOnDelete();

            // Copied from the instalment, not read through it: moving next
            // year's calendar must not silently re-age a bill already raised.
            $table->date('due_date');
            $table->unsignedSmallInteger('grace_days')->default(0);

            // What was charged before any concession. The concession is its own
            // ledger entry, so the bill always shows both numbers.
            $table->decimal('gross_amount', 12, 2);

            // OPEN · CANCELLED · CARRIED · WRITTEN_OFF. Not "paid" - see above.
            $table->string('status', 12)->default('OPEN');
            $table->timestamps();

            $table->unique(
                ['fee_assignment_id', 'fee_head_id', 'instalment_seq'],
                'uq_fee_demand',
            );
            $table->index(['school_id', 'student_id', 'due_date'], 'idx_fee_demands_student');
            $table->index(['school_id', 'academic_session_id', 'status', 'due_date'], 'idx_fee_demands_due');
        });

        Schema::create('fee_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            // Null for money that belongs to the student rather than to one
            // bill line - an advance, a refund of one.
            $table->foreignId('fee_demand_id')->nullable()->constrained()->nullOnDelete();

            // charge · concession · fine · payment · waiver · adjustment ·
            // refund · carry_forward · reversal
            $table->string('type', 16);
            // Signed. Positive: the student owes more.
            $table->decimal('amount', 12, 2);

            // When it was written down, and the day it counts for. A payment
            // entered on Monday for a cheque dated Friday has two dates, and
            // the day-book needs the second one.
            $table->dateTime('posted_at', 3);
            $table->date('value_date');

            // What caused it - a receipt, a concession grant, a fine rule.
            // Kept loose on purpose: the tables that will fill it are M08-07
            // and M08-09, and this one is append-only, so it cannot be altered
            // to add their keys later.
            $table->string('reference_type', 40)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();

            // A correction is a new row that negates an old one, never an edit.
            $table->foreignId('reversal_of_id')->nullable()->constrained('fee_ledger_entries');
            $table->string('reason', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            // created_at only: an append-only row is never updated, and an
            // updated_at column on it would be an invitation.
            $table->timestamp('created_at')->nullable();

            $table->index(['school_id', 'student_id'], 'idx_fee_ledger_student');
            $table->index(['fee_demand_id'], 'idx_fee_ledger_demand');
            $table->index(['school_id', 'value_date', 'type'], 'idx_fee_ledger_daybook');
            $table->index(['reference_type', 'reference_id'], 'idx_fee_ledger_reference');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_ledger_entries');
        Schema::dropIfExists('fee_demands');
        Schema::dropIfExists('fee_assignments');
    }
};
