<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a mid-year admission's bill starts - the school's own choice, set on
 * Fee setup (owner, 2026-10-06; docs/design/fees-mid-year-billing.md).
 *
 * One row per school. No row is the rule the module shipped with - billed
 * from the instalment the child joins in (JOINING) - so nothing changes for a
 * school until it saves the setting. The two values are system behaviours
 * kept in code (FeeRules), not a list a school extends, so this is a short
 * code column and not a lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_billing_rules')) {
            return;
        }

        Schema::create('fee_billing_rules', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // JOINING · SESSION_START - FeeRules::MID_YEAR_FROM_*.
            $table->string('mid_year_from', 20)->default('JOINING');
            $table->timestamps();

            $table->unique('school_id', 'uq_fee_billing_rules_school');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_billing_rules');
    }
};
