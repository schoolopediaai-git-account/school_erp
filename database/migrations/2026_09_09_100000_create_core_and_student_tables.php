<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Core scoping tables plus the student module.
 *
 * school_id and academic_session_id are here from day 1 even though this is a
 * single-school deployment (ADR-012). Adding them now is free; retrofitting
 * them across 150 tables later is months, and every query has to be re-audited.
 *
 * Enrollment is a first-class entity (6.2): class and section live there, per
 * session, never on the student. Putting them on Student is the single most
 * common modelling mistake in a school ERP - it breaks promotion, historical
 * reports and last year's marksheet all at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schools', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('board_code', 20)->default('CBSE');
            $table->string('affiliation_no', 50)->nullable();
            $table->string('udise_code', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 20)->nullable();
            $table->text('address')->nullable();
            $table->timestamps();
        });

        Schema::create('academic_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 20);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('is_current')->default(false);
            $table->boolean('is_locked')->default(false);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'uq_academic_sessions_school_name');
        });

        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('admission_no', 30);
            $table->date('admission_date');
            $table->string('admission_type', 20)->default('NEW');

            // Identity
            $table->string('first_name', 60);
            $table->string('middle_name', 60)->nullable();
            $table->string('last_name', 60);
            $table->date('dob');
            $table->string('gender', 1);
            $table->string('place_of_birth', 80)->nullable();
            $table->string('blood_group', 5)->nullable();
            $table->string('nationality', 40)->default('Indian');
            $table->string('religion_code', 10)->nullable();
            $table->string('category_code', 10);
            $table->string('mother_tongue_code', 10)->nullable();
            $table->string('aadhaar', 20)->nullable();
            $table->string('identification_mark_1', 120)->nullable();
            $table->string('identification_mark_2', 120)->nullable();

            // Board and statutory
            $table->string('board_code', 20)->default('CBSE');
            $table->string('apaar_id', 30)->nullable();
            $table->string('pen', 30)->nullable();
            $table->string('board_reg_no', 40)->nullable();
            $table->boolean('is_rte')->default(false);
            $table->boolean('is_single_girl_child')->default(false);
            $table->boolean('is_single_parent')->default(false);
            $table->boolean('is_cwsn')->default(false);
            $table->string('udid', 30)->nullable();

            // Contact
            $table->text('permanent_address')->nullable();
            $table->string('permanent_city', 80)->nullable();
            $table->string('permanent_district', 80)->nullable();
            $table->string('permanent_state', 80)->nullable();
            $table->string('permanent_pin', 6)->nullable();
            $table->string('emergency_name', 120)->nullable();
            $table->string('emergency_relationship', 20)->nullable();
            $table->string('emergency_mobile', 10)->nullable();

            // Previous school
            $table->string('prev_school_name', 160)->nullable();
            $table->string('prev_board_code', 20)->nullable();
            $table->string('prev_class_code', 10)->nullable();
            $table->string('tc_number', 60)->nullable();
            $table->date('tc_date')->nullable();

            // Health and other
            $table->string('allergies', 200)->nullable();
            $table->string('chronic_conditions', 200)->nullable();
            $table->boolean('needs_transport')->default(false);
            $table->string('concession_type', 60)->nullable();

            // A state machine, not a vocabulary - code branches on it (ADR-017)
            $table->string('status', 20)->default('ACTIVE');

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'admission_no'], 'uq_students_school_admission_no');
            $table->index(['school_id', 'status'], 'idx_students_school_status');
            $table->index(['school_id', 'last_name', 'first_name'], 'idx_students_school_name');
        });

        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('class_code', 10);
            $table->string('section', 10)->nullable();
            $table->string('stream_code', 10)->nullable();
            $table->string('roll_no', 10)->nullable();
            $table->string('house', 40)->nullable();
            $table->string('status', 20)->default('ACTIVE');
            $table->timestamps();

            $table->unique(['academic_session_id', 'student_id'], 'uq_enrollments_session_student');
            $table->index(['school_id', 'academic_session_id', 'class_code', 'section'], 'idx_enrollments_class');
        });

        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('relationship', 20);
            $table->string('name', 120);
            $table->string('mobile', 10)->nullable();
            $table->string('email')->nullable();
            $table->string('qualification', 80)->nullable();
            $table->string('occupation', 80)->nullable();
            $table->string('organisation', 120)->nullable();
            $table->decimal('annual_income', 12, 2)->nullable();
            $table->string('aadhaar', 20)->nullable();
            $table->boolean('is_primary_contact')->default(false);
            $table->timestamps();

            $table->index(['student_id', 'relationship'], 'idx_guardians_student_relationship');
        });

        Schema::create('student_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('disk', 30);
            $table->string('path', 255);
            $table->string('mime', 80);
            $table->string('extension', 10);
            $table->unsignedBigInteger('bytes');
            $table->string('original_name', 255);
            $table->unsignedBigInteger('original_bytes');
            $table->string('original_mime', 80);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['student_id', 'type'], 'idx_student_documents_student_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_documents');
        Schema::dropIfExists('guardians');
        Schema::dropIfExists('enrollments');
        Schema::dropIfExists('students');
        Schema::dropIfExists('academic_sessions');
        Schema::dropIfExists('schools');
    }
};
