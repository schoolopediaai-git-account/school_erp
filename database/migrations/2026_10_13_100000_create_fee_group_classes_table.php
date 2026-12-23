<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which classes a fee group is for (owner, 2026-10-13).
 *
 * "CLASS I FEE" is for Class I; one group may be for several classes when
 * their fees are the same (III, IV, V, VI). A class's students are then given
 * the group with one button, and a new admission gets it on admission - no
 * ticking class by class. Optional: a group with no class (a transport group)
 * is still given by ticks on "Assign to students".
 *
 * Resumable: it checks before it acts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_group_classes')) {
            return;
        }

        Schema::create('fee_group_classes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_group_id')->constrained('fee_groups')->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['fee_group_id', 'school_class_id'], 'uq_fee_group_classes');
            $table->index(['school_id', 'school_class_id'], 'idx_fee_group_classes_class');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_group_classes');
    }
};
