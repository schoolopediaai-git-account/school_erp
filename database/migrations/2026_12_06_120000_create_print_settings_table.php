<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A report's own print settings, saved from its print view (owner,
 * 2026-12-06): paper, orientation, margins, table lines and each section's
 * text size and bold. One row a school a report; everyone who opens that
 * report gets them. Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('print_settings')) {
            return;
        }

        Schema::create('print_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('report_key', 150);
            $table->json('settings');
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'report_key'], 'uq_print_settings_report');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_settings');
    }
};
