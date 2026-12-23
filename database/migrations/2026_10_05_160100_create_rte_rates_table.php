<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The government's per-child rate for RTE students, one per academic session
 * (design §5.10, RTE Act 12(2)): the claim for a child is their covered fees,
 * capped at this. `amount` null means no cap - the whole covered fee is
 * claimed.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rte_rates')) {
            return;
        }

        Schema::create('rte_rates', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            // Rupees a year per child; null = no cap.
            $table->decimal('amount', 12, 2)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'academic_session_id'], 'uq_rte_rates_session');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rte_rates');
    }
};
