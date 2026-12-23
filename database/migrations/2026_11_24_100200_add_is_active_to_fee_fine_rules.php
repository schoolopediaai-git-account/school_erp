<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether late fees are being added to the bills at all (owner, 2026-11-24:
 * "avi fine hata do, baad main new rule ke hisab se apply karna hai to
 * kardunga, uska ek button vi de dena"). Fee setup → Late fee → "Remove
 * unpaid late fees" takes every unpaid late fee off and turns this off, so
 * nothing comes back by itself; "Work out late fees now" turns it on and
 * adds them by the rule for every student at once - also how a school that
 * starts the ERP mid-session catches up. On by default: nothing changes for
 * a school until it presses one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'is_active')) {
            return;
        }

        Schema::table('fee_fine_rules', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('fine_on_one_time');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_fine_rules', 'is_active')) {
            Schema::table('fee_fine_rules', function (Blueprint $table) {
                $table->dropColumn('is_active');
            });
        }
    }
};
