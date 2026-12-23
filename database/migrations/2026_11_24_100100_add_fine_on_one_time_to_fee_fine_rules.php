<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a fee charged once (a line of a one-time plan: registration,
 * admission, CBSE registration) takes the late fee - the school's choice on
 * Fee setup → Late fee (owner, 2026-11-24: "one time fees hoga usmain fine
 * add hoga yea nehi hoga"). Off by default: one-time fees stay never late,
 * as decided on 2026-11-18.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'fine_on_one_time')) {
            return;
        }

        Schema::table('fee_fine_rules', function (Blueprint $table) {
            $table->boolean('fine_on_one_time')->default(false)->after('cap_percent');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'fine_on_one_time')) {
            Schema::table('fee_fine_rules', function (Blueprint $table) {
                $table->dropColumn('fine_on_one_time');
            });
        }
    }
};
