<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a CUSTOM notice is for, when the four broad groups are not the answer
 * (owner, 2026-09-26): "a notice can go to a single student, a single member
 * of staff, or by role - and to several of each, mixed".
 *
 * One row per chosen reader. `recipient_type` says which table
 * `recipient_id` points into - ROLE (roles), STAFF (staff) or STUDENT
 * (students; the student's parents read it). There is deliberately no foreign
 * key on recipient_id: it points into three tables. The ids are checked when
 * the notice is saved, and a reader who is later removed simply matches
 * nobody.
 *
 * The unique key keeps a reader chosen twice from being a row twice; the
 * (type, id) index is what visibility asks - "which notices name this role,
 * this member of staff, these children".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notice_recipients')) {
            return;
        }

        Schema::create('notice_recipients', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('notice_id')->constrained()->cascadeOnDelete();
            $table->string('recipient_type', 12);
            $table->unsignedBigInteger('recipient_id');
            $table->timestamps();

            $table->unique(['notice_id', 'recipient_type', 'recipient_id'], 'uq_notice_recipients_reader');
            $table->index(['recipient_type', 'recipient_id'], 'idx_notice_recipients_reader');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_recipients');
    }
};
