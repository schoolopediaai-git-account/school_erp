<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A month in which an advance's instalment is not cut (payroll design §8,
 * M16-11) - a festival month, a hardship. The schedule moves on by a month.
 * Taking a skip back deletes its row; only a month whose sheet is not yet
 * approved may be skipped or un-skipped, so no recovery ever depended on it.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_advance_skips')) {
            return;
        }

        Schema::create('staff_advance_skips', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('advance_id')->constrained('staff_advances')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['advance_id', 'year', 'month'], 'uq_staff_advance_skips_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_advance_skips');
    }
};
