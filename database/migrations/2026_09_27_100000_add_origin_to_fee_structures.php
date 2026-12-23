<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a fee structure came from (owner, 2026-09-25).
 *
 * Fees stopped being priced by class: the admin now picks fee heads, types an
 * amount and gives it to the students they select (HeadAssignmentService).
 * Each of those is still an ordinary published, immutable add-on structure -
 * so billing, receipts, dues and reports need no second path - but it is not
 * a price list anybody set up, and it must not clutter the screens that list
 * them.
 *
 *   SETUP  made on the Fee setup screen - a class price list or an add-on
 *   HEAD   made by assigning a head to students, one head at one amount
 *
 * Resumable: every step checks before it acts, because DDL is not
 * transactional and this may be re-run after a half-finished attempt.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fee_structures', 'origin')) {
            Schema::table('fee_structures', function (Blueprint $table) {
                $table->string('origin', 10)->default('SETUP')->after('is_addon');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'fee_structures')
            ->where('CONSTRAINT_NAME', 'chk_fee_structures_origin')
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE fee_structures ADD CONSTRAINT chk_fee_structures_origin CHECK (origin IN ('SETUP', 'HEAD'))");
        }
    }

    public function down(): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'fee_structures')
            ->where('CONSTRAINT_NAME', 'chk_fee_structures_origin')
            ->exists();

        if ($exists) {
            DB::statement('ALTER TABLE fee_structures DROP CONSTRAINT chk_fee_structures_origin');
        }

        if (Schema::hasColumn('fee_structures', 'origin')) {
            Schema::table('fee_structures', function (Blueprint $table) {
                $table->dropColumn('origin');
            });
        }
    }
};
