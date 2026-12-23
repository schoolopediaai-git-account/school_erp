<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The scanned pages of a paper admission form, in the order they were
 * uploaded. Kept for as long as the application is: the scan is the original
 * the typed values were read from, and staff check against it.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admission_scan_pages')) {
            return;
        }

        Schema::create('admission_scan_pages', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_application_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('disk', 30);
            $table->string('path', 255);
            $table->string('mime', 60);
            $table->unsignedInteger('bytes');
            $table->string('original_name', 255);
            $table->unsignedInteger('original_bytes');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['admission_application_id', 'position'], 'idx_admission_scan_page');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_scan_pages');
    }
};
