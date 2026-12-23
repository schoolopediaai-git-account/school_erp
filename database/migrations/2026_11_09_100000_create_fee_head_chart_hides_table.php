<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fee head taken off one fee chart (owner, 2026-11-09: the × on a head's
 * column - "fees head remove kar sake as per fees chart ke hisab se").
 *
 * A head on every chart (fee_heads.fee_chart_id null) is not drawn on a
 * chart it has a row for here. Presentation only, like the charts: billing
 * never reads it. Setting the head's "Show on" again clears its rows.
 *
 * Additive only, and safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_head_chart_hides')) {
            return;
        }

        Schema::create('fee_head_chart_hides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_head_id')->constrained('fee_heads')->cascadeOnDelete();
            $table->foreignId('fee_chart_id')->constrained('fee_charts')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['fee_head_id', 'fee_chart_id'], 'uq_fee_head_chart_hides');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_head_chart_hides');
    }
};
