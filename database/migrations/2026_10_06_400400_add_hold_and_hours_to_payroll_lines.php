<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salary hold, part payment and hours on a sheet row (payroll design §8,
 * M16-13, §17 Phase 2A).
 *
 *   held          the row is not paid in full with the sheet.
 *   pay_now       on a held row, the part paid with the sheet (part
 *                 payment); NULL = nothing now (a plain hold).
 *   hold_reason   why - documents pending, half now and half next week.
 *   released_*    the later payment of what was held: when, by whom, the
 *   release_*     day it was paid, the cash or bank account, its voucher.
 *   hours         hours worked, for staff paid by the hour.
 *
 * Two stored generated columns for the reports and the NEFT file, never
 * written: `paid_with_sheet` (net, or pay_now on a held row) and
 * `held_amount` (what was left in salary payable at payment).
 *
 * Resumable: each column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $add = function (string $column, callable $define): void {
            if (! Schema::hasColumn('payroll_lines', $column)) {
                Schema::table('payroll_lines', fn (Blueprint $table) => $define($table));
            }
        };

        $add('hours', fn (Blueprint $t) => $t->decimal('hours', 6, 2)->nullable()->after('payable_days'));
        $add('held', fn (Blueprint $t) => $t->boolean('held')->default(false)->after('payslip_no'));
        $add('pay_now', fn (Blueprint $t) => $t->decimal('pay_now', 12, 2)->nullable()->after('held'));
        $add('hold_reason', fn (Blueprint $t) => $t->string('hold_reason', 255)->nullable()->after('pay_now'));
        $add('held_by', fn (Blueprint $t) => $t->foreignId('held_by')->nullable()->after('hold_reason')->constrained('users')->nullOnDelete());
        $add('held_at', fn (Blueprint $t) => $t->dateTime('held_at')->nullable()->after('held_by'));
        $add('released_at', fn (Blueprint $t) => $t->dateTime('released_at')->nullable()->after('held_at'));
        $add('released_by', fn (Blueprint $t) => $t->foreignId('released_by')->nullable()->after('released_at')->constrained('users')->nullOnDelete());
        $add('release_paid_on', fn (Blueprint $t) => $t->date('release_paid_on')->nullable()->after('released_by'));
        $add('release_through_ledger_id', fn (Blueprint $t) => $t->foreignId('release_through_ledger_id')->nullable()->after('release_paid_on')->constrained('ledgers')->nullOnDelete());
        $add('release_voucher_id', fn (Blueprint $t) => $t->foreignId('release_voucher_id')->nullable()->after('release_through_ledger_id')->constrained('vouchers')->nullOnDelete());
        $add('paid_with_sheet', fn (Blueprint $t) => $t->decimal('paid_with_sheet', 12, 2)->nullable()->after('release_voucher_id')
            ->storedAs('CASE WHEN held THEN COALESCE(pay_now, 0) ELSE net END'));
        $add('held_amount', fn (Blueprint $t) => $t->decimal('held_amount', 12, 2)->nullable()->after('paid_with_sheet')
            ->storedAs('CASE WHEN held THEN net - COALESCE(pay_now, 0) ELSE 0 END'));
    }

    public function down(): void
    {
        foreach (['held_by', 'released_by', 'release_through_ledger_id', 'release_voucher_id'] as $fk) {
            if (Schema::hasColumn('payroll_lines', $fk)) {
                Schema::table('payroll_lines', fn (Blueprint $t) => $t->dropConstrainedForeignId($fk));
            }
        }

        foreach (['held_amount', 'paid_with_sheet', 'release_paid_on', 'released_at', 'held_at', 'hold_reason', 'pay_now', 'held', 'hours'] as $column) {
            if (Schema::hasColumn('payroll_lines', $column)) {
                Schema::table('payroll_lines', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
