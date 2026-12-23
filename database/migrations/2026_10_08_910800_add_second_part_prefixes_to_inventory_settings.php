<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Number prefixes for the second part's entries (M19-11, M19-27, M19-12,
 * M19-34): SALE/2026-27/0001 (sold), RET/ (returned), WO/ (damaged or lost),
 * ADJ/ (stock count correction), HND/ (a kit paid through fees, handed over).
 *
 * Resumable: each column only if missing.
 */
return new class extends Migration
{
    private const PREFIXES = [
        'sale_prefix' => 'SALE',
        'return_prefix' => 'RET',
        'writeoff_prefix' => 'WO',
        'adjustment_prefix' => 'ADJ',
        'handover_prefix' => 'HND',
    ];

    public function up(): void
    {
        foreach (self::PREFIXES as $column => $default) {
            if (! Schema::hasColumn('inventory_settings', $column)) {
                Schema::table('inventory_settings', fn (Blueprint $table) => $table->string($column, 10)->default($default)->after('reversal_prefix'));
            }
        }
    }

    public function down(): void
    {
        Schema::table('inventory_settings', fn (Blueprint $table) => $table->dropColumn(array_keys(self::PREFIXES)));
    }
};
