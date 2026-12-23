<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transfer certificates (M14-02, M14-03).
 *
 * A TC is a legal document: numbered, frozen once issued, and a reprint a
 * year later must be the same document. So the row keeps
 *
 *   - `data`        every printed item as it was issued (a JSON snapshot) -
 *                   the PDF is made from this and nothing else, never from
 *                   the student's record as it stands today;
 *   - `letterhead`  the school's header as it was on the day of issue, kept
 *                   apart from `data` because its images are large and the
 *                   list never reads them;
 *   - `pdf_path` / `pdf_sha256`  the PDF made at issue, on the private disk,
 *                   and its fingerprint - what every reprint hands over.
 *
 * `number` comes from DocumentNumberService (series TC, one register across
 * sessions) and is never reused: a cancelled TC keeps it.
 *
 * `live_student_id` is the student while the TC is a draft or issued, and
 * null once cancelled. Its unique key is the database's own guarantee of one
 * live TC per student - two clerks pressing "Prepare" together get one draft
 * between them, not two.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transfer_certificates')) {
            Schema::create('transfer_certificates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
                // Restrict, not cascade: MySQL 8 refuses a cascading key on a
                // column a stored generated column (live_student_id) is made
                // from - and a student is only ever soft-deleted anyway.
                $table->foreignId('student_id')->constrained()->restrictOnDelete();
                // The class and section the pupil last studied in - the list's filter.
                $table->foreignId('school_class_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
                // The enrolment the issue ended, so a cancel puts back that one.
                $table->foreignId('enrollment_id')->nullable()->constrained()->nullOnDelete();
                // Which certificate layout: the board profile's choice on the day it was prepared.
                $table->string('format', 30);
                $table->unsignedInteger('serial')->nullable();
                $table->string('number', 30)->nullable();
                $table->string('status', 12)->default('DRAFT');
                $table->json('data');
                $table->json('letterhead')->nullable();
                $table->date('application_date')->nullable();
                $table->date('issue_date')->nullable();
                // What was owed when it was issued, and why it was issued anyway.
                $table->decimal('dues_at_issue', 12, 2)->nullable();
                $table->string('dues_override_reason', 300)->nullable();
                // The student's status and enrolment status before the issue, for a cancel.
                $table->foreignId('previous_status_id')->nullable()->constrained('lookups')->nullOnDelete();
                $table->string('previous_enrollment_status', 20)->nullable();
                $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('issued_at')->nullable();
                $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 300)->nullable();
                // How often it was printed after the first time.
                $table->unsignedInteger('reprint_count')->default(0);
                $table->timestamp('first_printed_at')->nullable();
                $table->timestamp('last_printed_at')->nullable();
                $table->string('pdf_path', 255)->nullable();
                $table->char('pdf_sha256', 64)->nullable();
                $table->timestamps();

                $table->unique(['school_id', 'number'], 'uq_tc_number');
                $table->index(['school_id', 'status'], 'idx_tc_status');
                $table->index(['student_id'], 'idx_tc_student');
            });
        }

        if (! Schema::hasColumn('transfer_certificates', 'live_student_id')) {
            Schema::table('transfer_certificates', function (Blueprint $table) {
                $table->unsignedBigInteger('live_student_id')->nullable()
                    ->storedAs("CASE WHEN status IN ('DRAFT', 'ISSUED') THEN student_id END");
                $table->unique('live_student_id', 'uq_tc_live_student');
            });
        }

        // A state machine, not a vocabulary (PROJECT_PLAN 6): the code
        // branches on these three and nothing else.
        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'transfer_certificates')
            ->where('CONSTRAINT_NAME', 'chk_tc_status')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE transfer_certificates ADD CONSTRAINT chk_tc_status CHECK (status IN ('DRAFT', 'ISSUED', 'CANCELLED'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_certificates');
    }
};
