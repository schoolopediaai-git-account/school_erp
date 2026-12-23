<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The number prefix of "Ask for items" (M19-31): ASK/2026-27/0001.
 *
 * Resumable: the column only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inventory_settings', 'request_prefix')) {
            Schema::table('inventory_settings', fn (Blueprint $table) => $table->string('request_prefix', 10)->default('ASK')->after('reversal_prefix'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('inventory_settings', 'request_prefix')) {
            Schema::table('inventory_settings', fn (Blueprint $table) => $table->dropColumn('request_prefix'));
        }
    }
};
