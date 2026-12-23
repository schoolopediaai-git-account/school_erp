<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E-library settings, one row per school (docs/design/smart-class-elibrary-
 * plan.md 7, 9.4). In the **main** database, like chat_settings - only the
 * subjects, chapters, topics, PDFs and open log live in the smart class
 * database. Read with ElibrarySetting::current(), which makes the row with
 * the defaults the first time.
 *
 * Defaults (owner, Q6): a PDF up to 20 MB; readers may not download or print.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('elibrary_settings')) {
            return;
        }

        Schema::create('elibrary_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->unique('uq_elibrary_settings_school')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('max_upload_mb')->default(20);
            $table->boolean('allow_download')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('elibrary_settings');
    }
};
