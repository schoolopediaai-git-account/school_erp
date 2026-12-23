<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One component of a staff member's structure version: rupees for `fixed`,
 * a percent for `percent_of` and `percent_of_gross`, the default amount for a
 * `manual` one (payroll design §16.1). `is_override` marks a value that
 * departs from the template ("Template se alag").
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_salary_structure_lines')) {
            return;
        }

        Schema::create('staff_salary_structure_lines', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('structure_id')->constrained('staff_salary_structures')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('salary_components')->restrictOnDelete();
            $table->decimal('value', 12, 3)->nullable();
            $table->boolean('is_override')->default(false);
            $table->timestamps();

            $table->unique(['structure_id', 'component_id'], 'uq_staff_salary_structure_lines');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_salary_structure_lines');
    }
};
