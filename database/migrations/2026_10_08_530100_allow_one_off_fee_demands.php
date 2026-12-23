<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A bill line that belongs to no fee assignment (L-20): a one-off charge
 * raised by the system - a library fine - rather than by a price list.
 *
 * `fee_demands.fee_assignment_id` becomes nullable. Everything that walks an
 * assignment's lines (billing, re-billing, cancelling an assignment, the
 * head-wise and overview screens) therefore never sees a one-off line, and
 * everything that reads a student's lines (Collect fees, Fee dues, the
 * statement) does - which is exactly what a fine needs. The unique key
 * (assignment, head, instalment) does not bind a NULL assignment.
 *
 * Rollback: refused while any one-off line exists (a NULL cannot go back
 * into a NOT NULL column); remove the library fines' lines first.
 */
return new class extends Migration
{
    public function up(): void
    {
        $column = collect(Schema::getColumns('fee_demands'))->firstWhere('name', 'fee_assignment_id');

        if ($column !== null && ! $column['nullable']) {
            Schema::table('fee_demands', function (Blueprint $table) {
                $table->unsignedBigInteger('fee_assignment_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('fee_demands')->whereNull('fee_assignment_id')->exists()) {
            throw new RuntimeException('One-off fee lines (library fines) exist; fee_demands.fee_assignment_id cannot be made NOT NULL again.');
        }

        Schema::table('fee_demands', function (Blueprint $table) {
            $table->unsignedBigInteger('fee_assignment_id')->nullable(false)->change();
        });
    }
};
