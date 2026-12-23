<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a fee receipt takes its entry out of Accounts too (owner,
 * 2026-12-02): the voucher and the reversal that undid it - together nought -
 * are kept out of every book. The rows stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['vouchers', 'voucher_lines'] as $name) {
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
        foreach (['vouchers', 'voucher_lines'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex("idx_{$name}_removed");
                $table->dropColumn('removed_at');
            });
        }
    }
};
