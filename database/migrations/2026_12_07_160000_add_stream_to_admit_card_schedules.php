<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A saved exam schedule is now kept per stream as well (owner, 2026-12-07):
 * XI Arts and XI Commerce each keep their own ticks. Null = the whole class
 * or section, as every schedule saved before this was.
 *
 * Resumable: the column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('admit_card_schedules', 'stream_id')) {
            return;
        }

        Schema::table('admit_card_schedules', function (Blueprint $table) {
            $table->foreignId('stream_id')->nullable()->after('section_id')->constrained('lookups')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('admit_card_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stream_id');
        });
    }
};
