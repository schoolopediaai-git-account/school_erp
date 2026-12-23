<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Character certificates (M14-04).
 *
 * Issued in one step - there is no draft - and frozen from that moment, like
 * a transfer certificate. The row keeps
 *
 *   - `data`        the certificate as it was printed: the title, the number,
 *                   the school's wording with every token already filled in,
 *                   the values it was filled with, and the look - never read
 *                   from the template or the student's record again;
 *   - `images`      the student's photograph and the scanned signatures as
 *                   they were that day, apart from `data` because they are
 *                   large and the register never reads them;
 *   - `letterhead`  the school's header as it was that day.
 *
 * The PDF is made from these three whenever it is printed, with its dates and
 * file id pinned to the certificate, so a reprint is the same document.
 *
 * `number` comes from DocumentNumberService (series CC, one register across
 * sessions) and is never reused: a cancelled certificate keeps it.
 *
 * `live_student_id` is the student while the certificate stands and null once
 * it is cancelled. With the session beside it in a unique key it is the
 * database's own guarantee of one standing certificate per student per
 * session - two clerks issuing together, or a class issue running while one
 * is issued by hand, give one certificate between them.
 *
 * `batch` ties together the certificates of one "issue to the class", for
 * printing them as one PDF.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('character_certificates')) {
            Schema::create('character_certificates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
                // Restrict, not cascade: MySQL 8 refuses a cascading key on a
                // column a stored generated column (live_student_id) is made
                // from - and a student is only ever soft-deleted anyway.
                $table->foreignId('student_id')->constrained()->restrictOnDelete();
                $table->foreignId('enrollment_id')->nullable()->constrained()->nullOnDelete();
                // The class and section it was issued in - the register's filters.
                $table->foreignId('school_class_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
                $table->unsignedInteger('serial');
                $table->string('number', 30);
                $table->string('status', 12)->default('ISSUED');
                $table->foreignId('conduct_id')->nullable()->constrained('lookups')->nullOnDelete();
                $table->string('remarks', 500)->nullable();
                $table->date('leaving_date')->nullable();
                $table->date('issue_date');
                $table->json('data');
                $table->json('images')->nullable();
                $table->json('letterhead')->nullable();
                $table->char('batch', 26)->nullable();
                $table->timestamp('issued_at')->nullable();
                $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 300)->nullable();
                // How often it was printed after the first time.
                $table->unsignedInteger('reprint_count')->default(0);
                $table->timestamp('first_printed_at')->nullable();
                $table->timestamp('last_printed_at')->nullable();
                $table->timestamps();

                $table->unique(['school_id', 'number'], 'uq_cc_number');
                $table->index(['school_id', 'status'], 'idx_cc_status');
                $table->index(['student_id'], 'idx_cc_student');
                $table->index(['batch'], 'idx_cc_batch');
            });
        }

        if (! Schema::hasColumn('character_certificates', 'live_student_id')) {
            Schema::table('character_certificates', function (Blueprint $table) {
                $table->unsignedBigInteger('live_student_id')->nullable()
                    ->storedAs("CASE WHEN status = 'ISSUED' THEN student_id END");
                $table->unique(['live_student_id', 'academic_session_id'], 'uq_cc_live_student');
            });
        }

        // A state machine, not a vocabulary (PROJECT_PLAN 6).
        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'character_certificates')
            ->where('CONSTRAINT_NAME', 'chk_cc_status')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE character_certificates ADD CONSTRAINT chk_cc_status CHECK (status IN ('ISSUED', 'CANCELLED'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('character_certificates');
    }
};
