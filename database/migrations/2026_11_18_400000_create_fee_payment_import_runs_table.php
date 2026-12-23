<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A big fee payments sheet imported in the background (owner, 2026-11-18:
 * more than 500 rows go in parts of 50 on the `imports` queue, so the import
 * goes on with the browser minimised or closed - the host has no SSH and no
 * cron, the queue is worked from web requests and the /queue/tick link).
 *
 * The parts, the options and the report so far are kept in a JSON file
 * (`run_file`, under storage/app); the report becomes an Excel only when it
 * is downloaded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_payment_import_runs')) {
            return;
        }

        Schema::create('fee_payment_import_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            // Who pressed Import: the receipts are written as this user.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_name', 200);
            // The checked file and the run's JSON, relative to storage/app.
            $table->string('path');
            $table->string('run_file');
            // WAITING, DONE, FAILED, STOPPED
            $table->string('status', 10)->default('WAITING');
            // SETUP (previous year dues, transport fees), then ROWS.
            $table->string('phase', 10)->default('SETUP');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('done_rows')->default(0);
            $table->unsignedInteger('total_parts')->default(0);
            $table->unsignedInteger('done_parts')->default(0);
            // The totals once done (FeePaymentImportService::totals()).
            $table->json('totals')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // The person closed the finished run's card on the import page.
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status'], 'idx_fee_payment_import_runs_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_payment_import_runs');
    }
};
