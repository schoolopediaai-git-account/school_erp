<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Ledgers screen's "Group check" (docs/design/accounts-tally-plan.md
 * §3.5, M10-61): a ledger or group the school made itself is listed until
 * the accountant confirms it sits in the right Tally group. This is when he
 * did; null means not looked at yet.
 *
 * Resumable: each column added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['ledgers', 'account_groups'] as $table) {
            if (! Schema::hasColumn($table, 'group_checked_at')) {
                Schema::table($table, fn (Blueprint $t) => $t->dateTime('group_checked_at', 3)->nullable()->after('system_key'));
            }
        }
    }

    public function down(): void
    {
        foreach (['ledgers', 'account_groups'] as $table) {
            if (Schema::hasColumn($table, 'group_checked_at')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('group_checked_at'));
            }
        }
    }
};
