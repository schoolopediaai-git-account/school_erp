<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which Stock out entries gave a stock request (M19-31) - one request may be
 * given in parts, so many entries; one entry gives one request. A link table
 * rather than a column on stock_entries: those rows are append-only and
 * written only by StockService, so the link is made beside them, inside the
 * same transaction, without changing StockService::issue().
 *
 * Reached only through its request, so no school_id of its own.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_request_entries')) {
            Schema::create('stock_request_entries', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('stock_request_id')->constrained('stock_requests')->cascadeOnDelete();
                $table->foreignId('stock_entry_id')->unique('uq_stock_request_entries_entry')->constrained('stock_entries')->restrictOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_request_entries');
    }
};
