<?php

use App\Support\Lookups\StaffCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The staff record, shaped by what a CBSE or CISCE inspection actually asks for.
 *
 * Affiliation bye-laws want a personal file per teacher: qualification and its
 * proof, TET/CTET where the post requires it, the appointment letter, police
 * verification, medical fitness, and the UDISE+ teacher identifier. Payroll
 * wants the bank and PF details. None of that is optional at inspection, so
 * none of it is left to a spreadsheet beside the system.
 *
 * Vocabularies - designation, department, employment type, qualification,
 * marital status - are `lookups` rows, so a school adds "Music" without a
 * deployment (ADR-017). Status is not: code branches on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('lookups')->insert(array_map(
            fn (array $row) => $row + ['school_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            StaffCatalogue::rows(),
        ));

        Schema::create('staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();

            // A login is optional: the gardener is on the payroll and never
            // signs in. Deleting an account must not delete the person.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();

            // ---- appointment -------------------------------------------------
            $table->string('employee_code', 30);
            $table->foreignId('designation_id')->nullable()->constrained('lookups');
            $table->foreignId('department_id')->nullable()->constrained('lookups');
            $table->foreignId('employment_type_id')->nullable()->constrained('lookups');
            $table->date('joined_on');
            $table->date('left_on')->nullable();
            $table->string('status', 20)->default('ACTIVE');
            $table->boolean('is_teaching')->default(true);
            $table->foreignId('reports_to_id')->nullable()->constrained('staff')->nullOnDelete();

            // ---- person --------------------------------------------------------
            $table->string('first_name', 60);
            $table->string('middle_name', 60)->nullable();
            $table->string('last_name', 60);
            $table->date('dob');
            $table->foreignId('gender_id')->constrained('lookups');
            $table->foreignId('blood_group_id')->nullable()->constrained('lookups');
            $table->foreignId('category_id')->nullable()->constrained('lookups');
            $table->foreignId('religion_id')->nullable()->constrained('lookups');
            $table->foreignId('nationality_id')->nullable()->constrained('lookups');
            $table->foreignId('marital_status_id')->nullable()->constrained('lookups');
            $table->string('father_name', 120)->nullable();
            $table->string('spouse_name', 120)->nullable();
            $table->string('aadhaar', 20)->nullable();
            $table->string('pan', 12)->nullable();
            $table->boolean('is_cwsn')->default(false);
            $table->string('udid', 30)->nullable();

            // ---- contact -------------------------------------------------------
            $table->string('mobile', 10);
            $table->string('alternate_mobile', 10)->nullable();
            $table->string('email')->nullable();
            $table->text('current_address')->nullable();
            $table->string('current_city', 80)->nullable();
            $table->string('current_district', 80)->nullable();
            $table->string('current_state', 80)->nullable();
            $table->string('current_pin', 6)->nullable();
            $table->text('permanent_address')->nullable();
            $table->string('permanent_city', 80)->nullable();
            $table->string('permanent_district', 80)->nullable();
            $table->string('permanent_state', 80)->nullable();
            $table->string('permanent_pin', 6)->nullable();
            $table->string('emergency_name', 120)->nullable();
            $table->foreignId('emergency_relationship_id')->nullable()->constrained('lookups');
            $table->string('emergency_mobile', 10)->nullable();

            // ---- qualification, and what the board asks about it ----------------
            $table->foreignId('highest_qualification_id')->nullable()->constrained('lookups');
            $table->string('professional_qualification', 120)->nullable();
            $table->string('specialisation', 120)->nullable();
            $table->string('subjects_taught', 200)->nullable();
            $table->string('classes_taught', 120)->nullable();
            $table->decimal('experience_years', 4, 1)->nullable();
            $table->string('previous_employer', 160)->nullable();
            $table->string('previous_designation', 80)->nullable();

            // CBSE expects TET/CTET for most teaching posts, and 50 hours of
            // in-service training a year for every teacher.
            $table->boolean('is_tet_qualified')->default(false);
            $table->string('tet_roll_no', 40)->nullable();
            $table->unsignedSmallInteger('tet_year')->nullable();
            $table->unsignedSmallInteger('training_hours')->nullable();

            // UDISE+ teacher identifier - the staff equivalent of the PEN.
            $table->string('teacher_code', 30)->nullable();

            // ---- statutory and bank (M16 payroll extends this) -------------------
            $table->string('pf_uan', 20)->nullable();
            $table->string('esi_number', 20)->nullable();
            $table->string('bank_name', 80)->nullable();
            $table->string('bank_account_no', 30)->nullable();
            $table->string('bank_ifsc', 15)->nullable();
            $table->decimal('gross_salary', 12, 2)->nullable();

            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'employee_code'], 'uq_staff_school_code');
            $table->index(['school_id', 'status'], 'idx_staff_school_status');
            $table->index(['school_id', 'department_id'], 'idx_staff_school_department');
        });

        Schema::create('staff_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained()->cascadeOnDelete();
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

            // Police verification and medical fitness go stale. The record has
            // to know when, or the reminder cannot exist (M15-02).
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();

            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['staff_id', 'type'], 'idx_staff_documents_staff_type');
            $table->index(['school_id', 'expires_on'], 'idx_staff_documents_expiry');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_documents');
        Schema::dropIfExists('staff');

        DB::table('lookups')
            ->whereNull('school_id')
            ->whereIn('type', array_keys(StaffCatalogue::vocabularies()))
            ->delete();
    }
};
