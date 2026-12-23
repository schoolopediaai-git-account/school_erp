<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which fee charts a fee head is on - one row per chart, by foreign key
 * (owner, 2026-11-18: "koi vi fee head every chart ke liye apply nehi hona
 * chahiye, wo option hi hata do"; "link vi FK ke hisab se rakho"). There is
 * no "every chart" any more: a head is on the charts ticked on its drawer.
 * Each chart's classes still have their own amount (the fee groups).
 *
 * Filled once from what each head shows on today, so no chart gains or loses
 * a head: an every-chart head is linked to every chart it was not taken off
 * (fee_head_chart_hides), a one-chart head to its chart (fee_heads.fee_chart_id).
 * A head for picked students and a system head are on no chart.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fee_chart_heads')) {
            Schema::create('fee_chart_heads', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('fee_chart_id')->constrained()->cascadeOnDelete();
                $table->foreignId('fee_head_id')->constrained()->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['fee_chart_id', 'fee_head_id'], 'uq_fee_chart_heads');
            });
        }

        DB::statement("
            INSERT IGNORE INTO fee_chart_heads (school_id, fee_chart_id, fee_head_id, created_at, updated_at)
            SELECT h.school_id, c.id, h.id, NOW(), NOW()
            FROM fee_heads h
            JOIN fee_charts c ON c.school_id = h.school_id
            WHERE h.deleted_at IS NULL
              AND h.system_key IS NULL
              AND COALESCE(h.applies_to, 'ALL') <> 'CHOSEN'
              AND (
                    h.fee_chart_id = c.id
                 OR (h.fee_chart_id IS NULL AND NOT EXISTS (
                        SELECT 1 FROM fee_head_chart_hides x WHERE x.fee_head_id = h.id AND x.fee_chart_id = c.id
                    ))
              )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_chart_heads');
    }
};
