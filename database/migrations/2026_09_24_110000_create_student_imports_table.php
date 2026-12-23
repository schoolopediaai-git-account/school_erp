<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One upload of students from Excel (Students -> Import).
 *
 * The file is read on the `imports` queue a chunk at a time; `next_row` is
 * where the next chunk starts, and it moves inside each row's own
 * transaction - so a run cut short by the host's time limit picks up at the
 * first row it had not saved, and no row is ever imported twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_imports')) {
            return;
        }

        Schema::create('student_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // The session the classes and sections on the sheet are for.
            $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_name', 200);
            // The uploaded file, on the private disk.
            $table->string('disk', 20);
            $table->string('path');
            // QUEUED, RUNNING, DONE, FAILED
            $table->string('status', 10)->default('QUEUED');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            // 1-based data row (the heading row is not counted) to read next.
            $table->unsignedInteger('next_row')->default(1);
            // The "Not imported" workbook, once built; null when nothing was.
            $table->string('rejects_path')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'created_at'], 'idx_student_imports_recent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_imports');
    }
};
