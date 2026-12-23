<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tally's group structure on account_groups (docs/design/accounts-tally-plan.md
 * §3.4). Columns only; moving the existing groups under Tally's 28 is a
 * separate data migration.
 *
 *   tally_name     Tally's own name for the group ("Sundry Creditors"). Used
 *                  only at the Tally XML border; links stay by id (§3.4a).
 *                  Null on a school's own sub-group.
 *   affects_gross  Sales, Purchase, Direct Incomes, Direct Expenses: the first
 *                  half of Income & Expenditure, before the gross surplus.
 *   is_primary     One of Tally's 28 predefined groups: not renamed or removed.
 *
 * Resumable: each column added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'tally_name' => fn (Blueprint $t) => $t->string('tally_name', 80)->nullable()->after('name'),
            'affects_gross' => fn (Blueprint $t) => $t->boolean('affects_gross')->default(false)->after('nature'),
            'is_primary' => fn (Blueprint $t) => $t->boolean('is_primary')->default(false)->after('is_system'),
        ] as $column => $add) {
            if (! Schema::hasColumn('account_groups', $column)) {
                Schema::table('account_groups', $add);
            }
        }
    }

    public function down(): void
    {
        foreach (['tally_name', 'affects_gross', 'is_primary'] as $column) {
            if (Schema::hasColumn('account_groups', $column)) {
                Schema::table('account_groups', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
