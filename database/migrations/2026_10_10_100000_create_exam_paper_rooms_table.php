<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The room a section sits a paper in - typed on Admit cards and printed on
 * them. The paper's date and times are its class's (exam_subjects); only
 * the room differs from section to section, so it is a row of its own.
 * A class that runs no sections keeps its one room with a null section.
 *
 * Written only through AdmitCardService.
 *
 * Resumable: the table is created only if missing. The same table for the
 * live server is database/updates/admit-cards-2026-10-10.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('exam_paper_rooms')) {
            Schema::create('exam_paper_rooms', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained('schools')->cascadeOnDelete();
                $table->foreignId('exam_subject_id')->constrained('exam_subjects')->cascadeOnDelete();
                $table->foreignId('section_id')->nullable()->constrained('sections')->cascadeOnDelete();
                $table->string('room', 60);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['exam_subject_id', 'section_id'], 'uq_exam_paper_rooms_paper_section');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_paper_rooms');
    }
};
