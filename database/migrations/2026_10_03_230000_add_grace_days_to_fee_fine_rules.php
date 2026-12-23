<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many days after a due date the late fee starts, set with the rest of
 * the late fee on Fee setup (owner, 2026-10-03: "due date over hone se kitne
 * din baad se fine applicable hoga").
 *
 * One figure for the whole school, in place of each plan's own. Null - a
 * school that has not saved its late fee yet - keeps each bill's own grace,
 * so nothing moves until it does.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'grace_days')) {
            return;
        }

        Schema::table('fee_fine_rules', function (Blueprint $table) {
            $table->unsignedSmallInteger('grace_days')->nullable()->after('mode');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'grace_days')) {
            Schema::table('fee_fine_rules', function (Blueprint $table) {
                $table->dropColumn('grace_days');
            });
        }
    }
};
