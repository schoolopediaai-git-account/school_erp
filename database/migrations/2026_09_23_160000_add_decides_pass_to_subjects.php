<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a subject decides a pass or a fail - a tick, now that its pass
 * mark is a number set with each exam's marks distribution rather than a
 * percentage on the subject (owner, 2026-09-23). A school's own subject -
 * Moral Science, GK - is often marked but never fails anybody.
 *
 * A subject that had no pass percentage decided nothing before, so it starts
 * unticked; every other starts ticked.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('subjects', 'decides_pass')) {
            Schema::table('subjects', function (Blueprint $table) {
                $table->boolean('decides_pass')->default(true)->after('practical_pass_percent');
            });
        }

        DB::table('subjects')->whereNull('pass_percent')->update(['decides_pass' => false]);
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropColumn('decides_pass');
        });
    }
};
