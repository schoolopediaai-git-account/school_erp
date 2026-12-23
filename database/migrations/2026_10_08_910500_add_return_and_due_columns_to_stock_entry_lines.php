<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a line of the second part's entries points at (M19-11, M19-27,
 * M19-34):
 *
 *   return_of_line_id      a student's return: the sale (or handover) line
 *                          the things were bought on - the most that can
 *                          come back, and the cost they come back in at
 *   stock_loan_id          a return from staff or a department: the loan it
 *                          closes (part or all of)
 *   stock_handover_due_id  a handover: the "Dena baaki" row it gives against
 *   cost_amount            the line's value at average cost. On a sale the
 *                          line's `amount` is the sale value and this is what
 *                          the stock cost; on the kinds that move at cost the
 *                          two are equal
 *
 * Resumable: each column only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $add = function (string $column, callable $define): void {
            if (! Schema::hasColumn('stock_entry_lines', $column)) {
                Schema::table('stock_entry_lines', fn (Blueprint $table) => $define($table));
            }
        };

        $add('cost_amount', fn (Blueprint $t) => $t->decimal('cost_amount', 12, 2)->default(0)->after('amount'));
        $add('return_of_line_id', fn (Blueprint $t) => $t->foreignId('return_of_line_id')->nullable()->after('reason_id')->constrained('stock_entry_lines')->restrictOnDelete());
        $add('stock_loan_id', fn (Blueprint $t) => $t->foreignId('stock_loan_id')->nullable()->after('return_of_line_id')->constrained('stock_loans')->restrictOnDelete());
        $add('stock_handover_due_id', fn (Blueprint $t) => $t->foreignId('stock_handover_due_id')->nullable()->after('stock_loan_id')->constrained('stock_handover_dues')->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('return_of_line_id');
            $table->dropConstrainedForeignId('stock_loan_id');
            $table->dropConstrainedForeignId('stock_handover_due_id');
            $table->dropColumn('cost_amount');
        });
    }
};
