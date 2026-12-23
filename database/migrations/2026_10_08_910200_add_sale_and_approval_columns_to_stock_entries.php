<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the second part of inventory needs on an entry's head
 * (inventory-module.md §5.3-§5.6, §5.9; M19-11, M19-27, M19-12, M19-34):
 *
 *   payment          how a sale to a student is paid: now (cash / UPI at the
 *                    store - the entry's own number is the receipt), fee_dues
 *                    (added to the student's fees as a one-off bill line),
 *                    fees_paid (a kit already paid through fees, handed over),
 *                    exchange (a size swap, no money), refund (money handed
 *                    back on a student's return)
 *   payment_mode_id  the payment_mode list (Cash, UPI...) when paid now / refunded
 *   payment_ref      a UPI or cheque reference, as typed
 *   fee_demand_id    the bill line a fee_dues sale raised (Fees owns it)
 *   linked_entry_id  an exchange's sale -> the return it belongs to
 *   return_from      a return's source: staff, department, student, vendor
 *   cost_amount      the stock's value at average cost - for a sale beside
 *                    total_amount (what the student pays); equal to it on
 *                    the kinds that move stock at cost
 *   rejected_*       a write-off refused at approval
 *
 * While an entry is `pending` (a write-off over the approval limit) its
 * totals may still change once, at approval; after that never (the model).
 *
 * Resumable: each column only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        $add = function (string $column, callable $define): void {
            if (! Schema::hasColumn('stock_entries', $column)) {
                Schema::table('stock_entries', fn (Blueprint $table) => $define($table));
            }
        };

        $add('payment', fn (Blueprint $t) => $t->string('payment', 10)->nullable()->after('student_id'));
        $add('payment_mode_id', fn (Blueprint $t) => $t->foreignId('payment_mode_id')->nullable()->after('payment')->constrained('lookups')->restrictOnDelete());
        $add('payment_ref', fn (Blueprint $t) => $t->string('payment_ref', 60)->nullable()->after('payment_mode_id'));
        $add('fee_demand_id', fn (Blueprint $t) => $t->foreignId('fee_demand_id')->nullable()->after('payment_ref')->constrained('fee_demands')->restrictOnDelete());
        $add('linked_entry_id', fn (Blueprint $t) => $t->foreignId('linked_entry_id')->nullable()->after('fee_demand_id')->constrained('stock_entries')->restrictOnDelete());
        $add('return_from', fn (Blueprint $t) => $t->string('return_from', 12)->nullable()->after('linked_entry_id'));
        $add('cost_amount', fn (Blueprint $t) => $t->decimal('cost_amount', 12, 2)->default(0)->after('total_amount'));
        $add('rejected_by', fn (Blueprint $t) => $t->foreignId('rejected_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete());
        $add('rejected_at', fn (Blueprint $t) => $t->timestamp('rejected_at')->nullable()->after('rejected_by'));
        $add('rejected_reason', fn (Blueprint $t) => $t->string('rejected_reason', 300)->nullable()->after('rejected_at'));

        $this->check('chk_stock_entries_payment', "payment IS NULL OR payment IN ('now','fee_dues','fees_paid','exchange','refund')");
        $this->check('chk_stock_entries_return_from', "return_from IS NULL OR return_from IN ('staff','department','student','vendor')");
        $this->check('chk_stock_entries_cost', 'cost_amount >= 0');
    }

    public function down(): void
    {
        foreach (['chk_stock_entries_payment', 'chk_stock_entries_return_from', 'chk_stock_entries_cost'] as $name) {
            if ($this->exists($name)) {
                DB::statement("ALTER TABLE stock_entries DROP CONSTRAINT {$name}");
            }
        }

        Schema::table('stock_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_mode_id');
            $table->dropConstrainedForeignId('fee_demand_id');
            $table->dropConstrainedForeignId('linked_entry_id');
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['payment', 'payment_ref', 'return_from', 'cost_amount', 'rejected_at', 'rejected_reason']);
        });
    }

    private function check(string $name, string $rule): void
    {
        if (! $this->exists($name)) {
            DB::statement("ALTER TABLE stock_entries ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }

    private function exists(string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'stock_entries')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();
    }
};
