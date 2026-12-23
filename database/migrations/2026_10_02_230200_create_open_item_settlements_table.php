<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What cleared how much of an open item (M10-40). Append-only, like voucher
 * lines: a cancelled payment writes a negative settlement against the same
 * item, it never edits or deletes the first.
 *
 * `voucher_id` is the payment (or the discount journal) that settled it; null
 * when an advance already paid is set against a bill - no money moves then.
 * `settled_on` is that voucher's date, copied, so ageing as of a date is one
 * query.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('open_item_settlements')) {
            Schema::create('open_item_settlements', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('open_item_id')->constrained('open_items');
                $table->foreignId('voucher_id')->nullable()->constrained('vouchers');
                $table->date('settled_on');
                $table->decimal('amount', 12, 2);
                $table->dateTime('created_at', 3)->nullable();

                $table->index(['school_id', 'open_item_id'], 'idx_settlements_item');
                $table->index(['school_id', 'voucher_id'], 'idx_settlements_voucher');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'open_item_settlements')
            ->where('CONSTRAINT_NAME', 'chk_settlement_amount')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE open_item_settlements ADD CONSTRAINT chk_settlement_amount CHECK (amount <> 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('open_item_settlements');
    }
};
