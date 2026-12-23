<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A copy lent to a member (LIBRARY_PLAN.md §7): when it went out, when it is
 * due, when and in what state it came back - or that the entry was a
 * mistake and was cancelled.
 *
 * `open_copy_id` is the copy while the issue is open (not returned, not
 * cancelled) and NULL after. Its unique key is the database's own refusal
 * of one copy being out twice, behind the row lock LibraryCirculationService
 * takes - two counters scanning the same book cannot both lend it.
 *
 * What happened, step by step, is in library_issue_events.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_issues')) {
            Schema::create('library_issues', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('library_id')->constrained('libraries')->restrictOnDelete();
                $table->foreignId('academic_session_id')->constrained('academic_sessions')->restrictOnDelete();
                $table->foreignId('library_copy_id')->constrained('library_copies')->restrictOnDelete();
                $table->foreignId('library_member_id')->constrained('library_members')->restrictOnDelete();
                $table->dateTime('issued_at');
                $table->date('due_on');
                $table->dateTime('returned_at')->nullable();
                $table->unsignedTinyInteger('renew_count')->default(0);
                $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
                // ok, damaged, lost - LibraryIssue::CONDITION_*.
                $table->string('return_condition', 10)->nullable();
                // Why the librarian lent past a warning (the member's limit).
                $table->string('override_reason', 255)->nullable();
                $table->dateTime('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 255)->nullable();
                $table->unsignedBigInteger('open_copy_id')
                    ->nullable()
                    ->storedAs('IF(returned_at IS NULL AND cancelled_at IS NULL, library_copy_id, NULL)');
                $table->timestamps();

                $table->unique('open_copy_id', 'uq_library_issues_open_copy');
                $table->index(['library_member_id', 'returned_at'], 'idx_library_issues_member');
                $table->index(['school_id', 'library_id', 'returned_at', 'due_on'], 'idx_library_issues_library');
                $table->index(['school_id', 'issued_at'], 'idx_library_issues_issued');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'library_issues')
            ->where('CONSTRAINT_NAME', 'chk_library_issues_condition')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE library_issues ADD CONSTRAINT chk_library_issues_condition CHECK (return_condition IS NULL OR return_condition IN ('ok','damaged','lost'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_issues');
    }
};
