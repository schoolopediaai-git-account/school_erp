<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Document number counters (ADR-010, M01-16): one row per (school, series,
 * session), read with a row lock inside the transaction that uses the number.
 *
 * `session_key` is the session's id, or 0 for a series that runs across every
 * session (the transfer certificate register). A plain column rather than a
 * nullable session id, because MySQL treats NULLs as distinct in a unique key
 * and two "no session" rows would slip past it.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('document_sequences')) {
            return;
        }

        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // TC, and in time RECEIPT and ADMISSION.
            $table->string('series', 30);
            $table->unsignedBigInteger('session_key')->default(0);
            // The last number handed out; the next is this plus one.
            $table->unsignedBigInteger('last_value')->default(0);
            $table->timestamps();

            $table->unique(['school_id', 'series', 'session_key'], 'uq_document_sequence');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
    }
};
