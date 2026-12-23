<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admit card choices for the whole school, every exam alike (owner,
 * 2026-12-06): whether the card prints the admission no., and the
 * principal's scanned signature (a PNG on the private disk), printed above
 * the Principal line. One row a school; no row = admission no. printed, no
 * signature. Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admit_card_options')) {
            return;
        }

        Schema::create('admit_card_options', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->boolean('show_admission_no')->default(true);
            $table->string('principal_signature')->nullable();
            $table->timestamps();

            $table->unique('school_id', 'uq_admit_card_options_school');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admit_card_options');
    }
};
