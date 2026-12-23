<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The history of a complaint (front-desk-module.md §6.2, M23-32): every note,
 * every status change, every "given to". Insert only - a wrong note is put
 * right by a new one, never by changing the old (ComplaintUpdate refuses an
 * update or a delete).
 *
 * status_from / status_to are equal when the status did not move.
 * assigned_staff_id is set on the row that gave the complaint to somebody.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('complaint_updates')) {
            return;
        }

        Schema::create('complaint_updates', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('complaint_id')->constrained('complaints')->cascadeOnDelete();
            $table->text('note')->nullable();
            $table->string('status_from', 12)->nullable();
            $table->string('status_to', 12);
            $table->foreignId('assigned_staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Copied in: "User #14 closed it" is no use once the login is gone.
            $table->string('user_name', 120)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['complaint_id', 'id'], 'idx_complaint_updates_complaint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_updates');
    }
};
