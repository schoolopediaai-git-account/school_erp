<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Done" on a piece of homework, one row per child (M06-01, owner
 * 2026-09-26): once the child has done it and handed it in at school, a
 * parent says so on the app or the website, and the teacher who set it is
 * told.
 *
 * **A row is the fact, its absence the other answer.** There is no status
 * column: done is a row, not done is no row, and undo deletes it. So the
 * unique key (homework, student) is the whole idempotency story - marking
 * twice can never make two rows, nor send the teacher two notifications.
 *
 * `marked_by` is the parent's login, kept so the teacher reads "marked done by
 * Subodh Das"; it goes null rather than taking the row with it if that login
 * is ever removed. `marked_at` is its own column, not created_at, so what the
 * teacher is told is a named fact rather than a timestamp convention.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('homework_completions')) {
            return;
        }

        Schema::create('homework_completions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('homework_id')->constrained('homeworks')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('marked_at');
            $table->timestamps();

            $table->unique(['homework_id', 'student_id'], 'uq_homework_completions_child');
            // A child's own list: "which of Tushar's homework is done".
            $table->index(['student_id', 'homework_id'], 'idx_homework_completions_student');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homework_completions');
    }
};
