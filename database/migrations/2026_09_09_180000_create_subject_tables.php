<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subjects, and the marks scheme that decides whether a child passes.
 *
 * `type` and `category` are code columns, not `lookups` rows: the application
 * branches on them. A practical subject shows practical marks and a
 * co-scholastic one is graded rather than marked, so a value invented in
 * Settings that the code has never heard of would be a subject the exam module
 * does not know how to mark (same reasoning that keeps `students.status` out of
 * `lookups` - ADR-017).
 *
 * Marks live in two places on purpose. The **subject** carries the school's
 * default scheme - that is the "subject-wise passing marks" a school sets once.
 * The **class-subject assignment** may override it, because CBSE marks Class X
 * English at 80 + 20 and Class VI English out of 100, and one number cannot be
 * both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code', 12);
            $table->string('name', 80);
            // Printed on a marksheet column heading, where "Social Science"
            // does not fit.
            $table->string('short_name', 20)->nullable();

            // THEORY | PRACTICAL | BOTH
            $table->string('type', 12)->default('THEORY');
            // SCHOLASTIC | CO_SCHOLASTIC - the second is graded, not marked.
            $table->string('category', 20)->default('SCHOLASTIC');
            $table->boolean('is_elective')->default(false);

            // The default scheme. A component a subject does not have is 0,
            // never null: "no practical" and "practical worth nothing" have to
            // read the same way to every report.
            $table->unsignedSmallInteger('theory_max')->default(0);
            $table->unsignedSmallInteger('theory_pass')->default(0);
            $table->unsignedSmallInteger('practical_max')->default(0);
            $table->unsignedSmallInteger('practical_pass')->default(0);
            $table->unsignedSmallInteger('internal_max')->default(0);
            $table->unsignedSmallInteger('internal_pass')->default(0);

            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'code'], 'uq_subjects_school_code');
            $table->index(['school_id', 'sort_order'], 'idx_subjects_order');
        });

        // Which classes actually run a subject, and what it is marked out of
        // there. Null on a component means "use the subject's own number", so
        // a school that marks everything the same way fills nothing in.
        Schema::create('class_subject', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();

            $table->unsignedSmallInteger('theory_max')->nullable();
            $table->unsignedSmallInteger('theory_pass')->nullable();
            $table->unsignedSmallInteger('practical_max')->nullable();
            $table->unsignedSmallInteger('practical_pass')->nullable();
            $table->unsignedSmallInteger('internal_max')->nullable();
            $table->unsignedSmallInteger('internal_pass')->nullable();

            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_class_id', 'subject_id'], 'uq_class_subject');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_subject');
        Schema::dropIfExists('subjects');
    }
};
