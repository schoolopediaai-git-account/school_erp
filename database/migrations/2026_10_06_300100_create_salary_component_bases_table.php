<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a `percent_of` component is a percent of - one row per base, so
 * "17% of Basic + DA" is two rows (payroll design §4.1, §16.1).
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('salary_component_bases')) {
            return;
        }

        Schema::create('salary_component_bases', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('salary_components')->cascadeOnDelete();
            $table->foreignId('base_component_id')->constrained('salary_components')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['component_id', 'base_component_id'], 'uq_salary_component_bases');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_component_bases');
    }
};
