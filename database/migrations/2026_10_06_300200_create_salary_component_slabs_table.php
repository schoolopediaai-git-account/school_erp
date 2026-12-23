<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "So much gross, so much amount" - the bands of a `slab` component, such as
 * the state's professional tax (payroll design §4.2, §16.1). Effective-dated
 * as a set: the rows sharing the latest `effective_from` on or before the
 * month are that month's slab (ADR-011).
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('salary_component_slabs')) {
            return;
        }

        Schema::create('salary_component_slabs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('salary_components')->cascadeOnDelete();
            $table->date('effective_from');
            $table->decimal('from_amount', 12, 2);
            // Null = "and above".
            $table->decimal('to_amount', 12, 2)->nullable();
            $table->decimal('amount', 12, 2);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['component_id', 'effective_from'], 'idx_salary_component_slabs_from');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_component_slabs');
    }
};
