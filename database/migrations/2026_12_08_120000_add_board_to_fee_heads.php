<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fee head can be for one board's students only (owner, 2026-12-08): a
 * CBSE registration fee is billed to CBSE students, never to RBSE ones.
 * Null = every board, as every head saved before this was. Linked to the
 * board list (lookups) by id.
 *
 * Resumable: the column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_heads', 'board_id')) {
            return;
        }

        Schema::table('fee_heads', function (Blueprint $table) {
            $table->foreignId('board_id')->nullable()->after('applies_to')->constrained('lookups')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fee_heads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('board_id');
        });
    }
};
