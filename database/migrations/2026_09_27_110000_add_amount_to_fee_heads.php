<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fee head carries its own amount (owner, 2026-09-25).
 *
 * The amount is set once, on the head, in Fee setup step 1 - a year's worth,
 * or the one-time amount for a `charge_once` head. "Assign to students" only
 * shows it; it is no longer typed at every assignment.
 *
 * Nullable: a head that has never been given an amount is refused at
 * assignment until somebody sets one. Changing it later touches nothing
 * already assigned - those sit on immutable published versions (ADR-011).
 *
 * Resumable: DDL is not transactional, so it checks before it acts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fee_heads', 'amount')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->decimal('amount', 10, 2)->nullable()->after('charge_once');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_heads', 'amount')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->dropColumn('amount');
            });
        }
    }
};
