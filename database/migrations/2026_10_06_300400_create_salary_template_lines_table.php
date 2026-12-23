<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A template's components and their default value: rupees for a `fixed`
 * component, a percent for `percent_of` and `percent_of_gross`, a default
 * amount for `manual` (payroll design §16.1).
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('salary_template_lines')) {
            return;
        }

        Schema::create('salary_template_lines', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->constrained('salary_templates')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('salary_components')->restrictOnDelete();
            $table->decimal('value', 12, 3)->nullable();
            $table->timestamps();

            $table->unique(['template_id', 'component_id'], 'uq_salary_template_lines');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_template_lines');
    }
};
