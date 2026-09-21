<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files built on the `reports` queue (M12-07, PROJECT_PLAN.md 8.4).
 *
 * A class of report cards is forty pages of PDF; a whole school at result time
 * is hundreds. That does not belong in a web request, so the school asks for
 * it, the queue builds it, and the file waits here behind a signed link until
 * it expires.
 *
 * `kind` and `params` are deliberately general: the next export - tabulation
 * sheets, fee defaulters - is a new kind here, not a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->nullable()->constrained()->nullOnDelete();
            // report_cards, and whatever comes next.
            $table->string('kind', 40);
            // What a person reads: "Annual · Class VIII A".
            $table->string('label', 160);
            // What it was asked for: the setup, class and section.
            $table->json('params');
            // QUEUED, RUNNING, READY, FAILED
            $table->string('status', 10)->default('QUEUED');
            $table->string('disk', 20)->nullable();
            $table->string('path')->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->unsignedSmallInteger('pages')->nullable();
            $table->string('error', 300)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // Cleaned up after this: a marksheet is made again in seconds.
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'kind', 'created_at'], 'idx_report_files_recent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_files');
    }
};
