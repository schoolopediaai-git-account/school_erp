<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admission applications (M27-02, M27-07): filled online by a parent, or
 * read from a scanned paper form and checked by staff.
 *
 * The form's answers are kept in `data`, under the same keys the student
 * admission form uses (StudentRequest), so a converted student is made by the
 * same StudentService::admit() with the same rules - nothing is mapped twice.
 * The few columns beside it (class, names, date of birth, mobile) are copies
 * for the register's filters, sorting and the resume look-up.
 *
 * `resume_token_hash` is the SHA-256 of the secret in the applicant's resume
 * link - the secret itself is never stored.
 *
 * A scanned form also keeps what the reader returned: `extraction` (value,
 * confidence and note per field), `flags` (the fields staff must check),
 * `confirmed` (the ones they have), the raw model output and token usage.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admission_applications')) {
            Schema::create('admission_applications', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('serial');
                $table->string('application_no', 30);
                $table->string('source', 10);
                $table->string('status', 15)->default('DRAFT');
                $table->char('resume_token_hash', 64)->nullable();
                $table->json('data');
                $table->unsignedTinyInteger('step')->default(1);

                // Copies of the answers, for filters, sorting and look-ups.
                $table->foreignId('school_class_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('section_id')->nullable()->constrained()->nullOnDelete();
                $table->string('first_name', 60)->nullable();
                $table->string('last_name', 60)->nullable();
                $table->date('dob')->nullable();
                $table->string('contact_mobile', 10)->nullable();

                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('rejection_reason', 500)->nullable();
                $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('ip', 45)->nullable();

                // A scanned paper form, as read.
                $table->string('scan_status', 15)->nullable();
                $table->string('scan_error', 500)->nullable();
                $table->unsignedTinyInteger('scan_attempts')->default(0);
                $table->json('extraction')->nullable();
                $table->json('flags')->nullable();
                $table->json('confirmed')->nullable();
                $table->longText('ai_raw')->nullable();
                $table->string('ai_model', 60)->nullable();
                $table->unsignedInteger('ai_input_tokens')->nullable();
                $table->unsignedInteger('ai_output_tokens')->nullable();
                $table->timestamp('read_at')->nullable();

                $table->timestamps();
                $table->softDeletes();

                $table->unique(['school_id', 'application_no'], 'uq_admission_application_no');
                $table->unique('resume_token_hash', 'uq_admission_resume_token');
                $table->index(['school_id', 'status'], 'idx_admission_status');
                $table->index(['school_id', 'dob'], 'idx_admission_dob');
            });
        }

        // State machines, not vocabularies (PROJECT_PLAN 6): the code
        // branches on these and nothing else.
        $checks = [
            'chk_admission_status' => "status IN ('DRAFT', 'SUBMITTED', 'NEEDS_REVIEW', 'APPROVED', 'REJECTED')",
            'chk_admission_source' => "source IN ('ONLINE', 'OFFLINE')",
            'chk_admission_scan_status' => "scan_status IS NULL OR scan_status IN ('QUEUED', 'READING', 'DONE', 'FAILED', 'NOT_CONFIGURED')",
        ];

        foreach ($checks as $name => $check) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'admission_applications')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE admission_applications ADD CONSTRAINT {$name} CHECK ({$check})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_applications');
    }
};
