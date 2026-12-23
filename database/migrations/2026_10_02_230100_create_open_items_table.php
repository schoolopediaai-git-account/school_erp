<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bill-wise outstanding (M10-40, plan §5.9): a vendor's bill, or an advance
 * paid to a vendor, with what is left on it.
 *
 * Deliberately not tied to a financial year: a bill of 15 Feb 2026 that is
 * paid in May is still the same open item, still aged from 15 Feb. What has
 * been paid is the sum of its settlements (open_item_settlements), never a
 * column here; `status` only flips to settled once they add up.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('open_items')) {
            Schema::create('open_items', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('party_ledger_id')->constrained('ledgers');
                // The bill (PU) or the payment that made the advance (PV).
                $table->foreignId('voucher_id')->constrained('vouchers');
                // bill · advance
                $table->string('kind', 10);
                // The bill's own date: ageing counts from here, across years.
                $table->date('item_date');
                // The vendor's bill number.
                $table->string('reference', 60)->nullable();
                $table->decimal('amount', 12, 2);
                // open · settled · cancelled
                $table->string('status', 10)->default('open');
                $table->timestamps();

                $table->index(['school_id', 'party_ledger_id', 'status'], 'idx_open_items_party');
                $table->index(['school_id', 'status', 'item_date'], 'idx_open_items_age');
            });
        }

        foreach ([
            'chk_open_item_kind' => "kind IN ('bill', 'advance')",
            'chk_open_item_status' => "status IN ('open', 'settled', 'cancelled')",
            'chk_open_item_amount' => 'amount > 0',
        ] as $name => $rule) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'open_items')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE open_items ADD CONSTRAINT {$name} CHECK ({$rule})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('open_items');
    }
};
