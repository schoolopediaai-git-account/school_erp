<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One upload of staff from Excel (Staff -> Import) - the same shape as
 * student_imports, without a session: a staff record is not per year.
 *
 * `next_row` is where the next chunk starts, and it moves inside each row's
 * own transaction - so a run cut short by the host's time limit picks up at
 * the first row it had not saved, and no row is ever imported twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_imports')) {
            return;
        }

        Schema::create('staff_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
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

            $table->index(['school_id', 'created_at'], 'idx_staff_imports_recent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_imports');
    }
};
