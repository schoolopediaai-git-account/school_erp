<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The heads in a fee group, each at its own amount (owner, 2026-09-25).
 *
 * The same head can cost differently in two groups: Tuition is ₹12,000 in
 * "CLASS (I-V) FEE" and ₹18,000 in "CLASS (VI-VIII) FEE". The head's own
 * amount (fee_heads.amount) is only the default offered when it is added.
 *
 * Changing an amount here touches nothing already billed: every student
 * given the group sits on an immutable published version (ADR-011).
 *
 * Resumable: it checks before it acts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_group_heads')) {
            return;
        }

        Schema::create('fee_group_heads', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            // Carried like fee_structure_lines.school_id, so the row is scoped
            // by itself (ADR-012) and never trusts the group to do it.
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_group_id')->constrained('fee_groups')->cascadeOnDelete();
            // Heads are soft-deleted, never removed, so a row can never orphan.
            $table->foreignId('fee_head_id')->constrained('fee_heads')->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['fee_group_id', 'fee_head_id'], 'uq_fee_group_heads');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_group_heads');
    }
};
