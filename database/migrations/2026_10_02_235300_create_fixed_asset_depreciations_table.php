<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One asset's depreciation for one financial year (M10-33) - the per-asset
 * split of the year's single depreciation journal. The journal credits each
 * asset *ledger*; this row says how much of that came off each asset, so the
 * register can show accumulated depreciation and the written-down value.
 *
 * Written once with its voucher and never changed. When the journal is
 * cancelled its rows stop counting (they are read through the voucher's
 * status) and a new run writes new rows against the new journal.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fixed_asset_depreciations')) {
            return;
        }

        Schema::create('fixed_asset_depreciations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fixed_asset_id')->constrained('fixed_assets');
            $table->foreignId('financial_year_id')->constrained('financial_years');
            $table->foreignId('voucher_id')->constrained('vouchers');
            $table->decimal('opening_value', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->unsignedSmallInteger('days');
            $table->dateTime('created_at', 3)->nullable();

            $table->unique(['voucher_id', 'fixed_asset_id'], 'uq_fa_dep_voucher_asset');
            $table->index(['school_id', 'fixed_asset_id'], 'idx_fa_dep_asset');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_asset_depreciations');
    }
};
