<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The late fee rule's "From date" (owner, 2026-11-25: "konsa date ke baad se
 * late fee ka rule apply hoga" - "uske phele waal main koi fine nehi apply
 * hoga"). An instalment due before it never takes a late fee - the old fees
 * brought in from the school's sheet; one due on or after it takes the rule
 * in full, from its own due date. Null = every instalment.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'applies_from')) {
            return;
        }

        Schema::table('fee_fine_rules', function (Blueprint $table) {
            $table->date('applies_from')->nullable()->after('grace_days');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'applies_from')) {
            Schema::table('fee_fine_rules', function (Blueprint $table) {
                $table->dropColumn('applies_from');
            });
        }
    }
};
