<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The late fee, the school's own (owner, 2026-10-03: "fine kitna hoga wo
 * define karne ka option do fees setup main, school apna hisab se set
 * karega").
 *
 * One row per school. No row is the rule the module shipped with - ₹50 a
 * day, capped at a tenth of the instalment - so nothing changes for a school
 * until it saves its own. When the fine starts (days of grace) stays on each
 * instalment plan, where it already is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_fine_rules')) {
            return;
        }

        Schema::create('fee_fine_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // NONE · FLAT · PER_DAY · PERCENT_PER_MONTH - how the code works it out.
            $table->string('mode', 20)->default('PER_DAY');
            // Rupees: once (FLAT) or for each day late (PER_DAY).
            $table->decimal('amount', 10, 2)->default(50);
            // Percent of the unpaid fee for each month or part month late.
            $table->decimal('percent', 5, 2)->default(2);
            // A fine never more than this share of the instalment; null = no cap.
            $table->decimal('cap_percent', 5, 2)->nullable()->default(10);
            $table->timestamps();

            $table->unique('school_id', 'uq_fee_fine_rules_school');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_fine_rules');
    }
};
