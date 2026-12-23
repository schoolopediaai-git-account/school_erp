<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every step of an issue, in order: issued, renewed, returned, lost,
 * damaged, cancelled, fine waived - who did it and when. Append-only: a row
 * is written and never changed (LibraryIssueEvent refuses updates and
 * deletes), so a cancelled entry still shows that it was made.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_issue_events')) {
            Schema::create('library_issue_events', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('library_issue_id')->constrained('library_issues')->restrictOnDelete();
                // LibraryIssueEvent::ACTION_*.
                $table->string('action', 15);
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('note', 255)->nullable();
                $table->dateTime('created_at');

                $table->index(['library_issue_id', 'created_at'], 'idx_library_issue_events_issue');
                $table->index(['school_id', 'action', 'created_at'], 'idx_library_issue_events_action');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'library_issue_events')
            ->where('CONSTRAINT_NAME', 'chk_library_issue_events_action')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE library_issue_events ADD CONSTRAINT chk_library_issue_events_action CHECK (action IN ('issued','renewed','returned','lost','damaged','cancelled','fine_waived'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_issue_events');
    }
};
