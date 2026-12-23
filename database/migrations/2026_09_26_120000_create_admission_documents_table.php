<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The documents attached to an admission application - by the applicant
 * online, or by staff for a paper form. Stored through UploadHandler on the
 * private disk, like a student's documents, and copied onto the student's
 * record when the application is approved.
 *
 * `type_id` is the school's student document type list (lookups), the same
 * list the student's own documents use. One live document per type: a new
 * upload of a type replaces the one before (soft delete, the file stays).
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admission_documents')) {
            return;
        }

        Schema::create('admission_documents', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('type_id')->constrained('lookups')->restrictOnDelete();
            $table->string('disk', 30);
            $table->string('path', 255);
            $table->string('mime', 60);
            $table->string('extension', 10);
            $table->unsignedInteger('bytes');
            $table->string('original_name', 255);
            $table->unsignedInteger('original_bytes');
            $table->string('original_mime', 60);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['admission_application_id', 'type_id'], 'idx_admission_document_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_documents');
    }
};
