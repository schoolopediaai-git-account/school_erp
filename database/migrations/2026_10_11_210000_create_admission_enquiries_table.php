<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admission enquiries (front-desk-module.md §4, §8; M23-17): a family asking
 * about admission, before any form is filled. Written only by EnquiryService.
 *
 * `status` is a workflow the code branches on, not a school list, so it is a
 * CHECK, not a lookup:
 *
 *   NEW           just written down, nobody has talked to them since
 *   FOLLOW_UP     staff are talking to the family
 *   REGISTRATION  the family filled the form; an application may be linked
 *   ADMISSION     the application made a student (student_id) - set by the
 *                 application's approval, never by hand
 *   REJECTED      the family said no or there is no seat; reject_reason_id
 *                 is required, and reject_note when that reason works as OTHER
 *
 * source / reference / reject reason are lookups (ADR-017; LookupUsage
 * already names these columns). Remove is a soft delete.
 *
 * Resumable: the table is created only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admission_enquiries')) {
            Schema::create('admission_enquiries', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->restrictOnDelete();
                $table->string('child_name', 120);
                $table->string('guardian_name', 120);
                $table->string('mobile', 10);
                $table->string('email', 150)->nullable();
                $table->string('address', 300)->nullable();
                $table->foreignId('school_class_id')->constrained()->restrictOnDelete();
                $table->unsignedTinyInteger('children_count')->default(1);
                $table->string('note', 1000)->nullable();
                $table->date('enquired_on');
                $table->date('next_follow_up_on')->nullable();
                $table->foreignId('assigned_staff_id')->nullable()->constrained('staff')->nullOnDelete();
                $table->foreignId('source_id')->constrained('lookups')->restrictOnDelete();
                $table->foreignId('reference_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->string('status', 15)->default('NEW');
                $table->foreignId('reject_reason_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->string('reject_note', 500)->nullable();
                $table->foreignId('admission_application_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['school_id', 'status', 'next_follow_up_on'], 'idx_enquiries_status_next');
                $table->index(['school_id', 'mobile'], 'idx_enquiries_mobile');
                $table->index(['school_id', 'enquired_on'], 'idx_enquiries_enquired_on');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'admission_enquiries')
            ->where('CONSTRAINT_NAME', 'chk_enquiries_status')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE admission_enquiries ADD CONSTRAINT chk_enquiries_status CHECK (status IN ('NEW','FOLLOW_UP','REGISTRATION','ADMISSION','REJECTED'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_enquiries');
    }
};
