<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a fee entry takes it off the student's statement too, and one fee
 * of a receipt can go alone (owner, 2026-12-02). The rows stay, out of sight:
 * a ledger entry always with the reversal that undid it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['fee_ledger_entries', 'fee_receipt_lines'] as $name) {
            if (! Schema::hasColumn($name, 'removed_at')) {
                Schema::table($name, function (Blueprint $table) use ($name) {
                    $table->timestamp('removed_at')->nullable();
                    $table->index('removed_at', "idx_{$name}_removed");
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['fee_ledger_entries', 'fee_receipt_lines'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex("idx_{$name}_removed");
                $table->dropColumn('removed_at');
            });
        }
    }
};
