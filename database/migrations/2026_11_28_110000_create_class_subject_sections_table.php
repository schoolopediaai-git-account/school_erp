<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subjects by section (docs/design/subject-sections-plan.md §1): the sections
 * of a class a subject is taught in - Biology in XI Science, not XI Arts.
 *
 * **No rows for a class-subject means every section of that class**, so every
 * subject set up before this table keeps working exactly as it did, with no
 * data moved. Rows present limit the subject to those sections.
 *
 * Resumable: made only if missing (live gets the same table from
 * docs/design/subject-sections-update.sql).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('class_subject_sections')) {
            return;
        }

        Schema::create('class_subject_sections', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_subject_id')->constrained('class_subject')->cascadeOnDelete();
            $table->foreignId('section_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['class_subject_id', 'section_id'], 'uq_class_subject_sections');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_subject_sections');
    }
};
