<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A file or photo kept with a complaint (front-desk-module.md §6.1) - the
 * letter that came in, a photo of the broken window. The same five
 * attachment_* columns every stored file in the ERP carries
 * (Support\Files\Attachment), on the private uploads disk, read back only
 * through ComplaintService after the reader's access is checked.
 *
 * A table of its own so a complaint can carry more than one later on.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('complaint_files')) {
            return;
        }

        Schema::create('complaint_files', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('complaint_id')->constrained('complaints')->cascadeOnDelete();
            $table->string('attachment_disk', 20);
            $table->string('attachment_path');
            $table->string('attachment_name')->nullable();
            $table->string('attachment_mime', 120)->nullable();
            $table->unsignedInteger('attachment_bytes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('complaint_id', 'idx_complaint_files_complaint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_files');
    }
};
