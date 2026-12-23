<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The fixed asset register (M10-33): one row per thing the school owns and
 * depreciates - a tag, where it is, what it cost, how it wears out. The
 * money lives on the asset's ledger (Furniture, Computers...); this row is
 * what the ledger has no column for.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fixed_assets')) {
            Schema::create('fixed_assets', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('asset_tag', 40);
                $table->string('name', 150);
                $table->foreignId('ledger_id')->constrained('ledgers');
                $table->string('location', 120)->nullable();
                $table->date('purchased_on');
                $table->decimal('cost_amount', 12, 2);
                // wdv = written-down value, slm = straight line.
                $table->string('method', 3)->default('wdv');
                $table->decimal('rate_percent', 5, 2);
                // Depreciation charged before these books began (an asset older
                // than the go-live date); 0 for anything bought since.
                $table->decimal('opening_depreciation', 12, 2)->default(0);
                $table->date('disposed_on')->nullable();
                $table->decimal('disposal_amount', 12, 2)->nullable();
                $table->string('notes', 500)->nullable();
                // The purchase voucher, when the register posted it.
                $table->foreignId('voucher_id')->nullable()->constrained('vouchers');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->softDeletes();
                $table->timestamps();

                $table->unique(['school_id', 'asset_tag'], 'uq_fixed_assets_tag');
                $table->index(['school_id', 'ledger_id'], 'idx_fixed_assets_ledger');
            });
        }

        $this->check('chk_fixed_assets_method', "method IN ('wdv','slm')");
        $this->check('chk_fixed_assets_rate', 'rate_percent >= 0 AND rate_percent <= 100');
        $this->check('chk_fixed_assets_cost', 'cost_amount > 0');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'fixed_assets')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE fixed_assets ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_assets');
    }
};
