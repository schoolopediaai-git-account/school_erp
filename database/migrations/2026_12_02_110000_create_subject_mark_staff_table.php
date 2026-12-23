<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which of a subject's teachers may enter its marks (Settings -> Subjects ->
 * Teachers, owner 2026-12-02). No rows for a subject = its teachers and the
 * class teachers, as before. Read by MarkEntryService::teaching().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subject_mark_staff')) {
            return;
        }

        Schema::create('subject_mark_staff', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['subject_id', 'staff_id'], 'uq_subject_mark_staff');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subject_mark_staff');
    }
};
