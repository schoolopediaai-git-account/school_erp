<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A voucher (M10-03, ADR-009): one balanced entry with a number.
 *
 * Only the status columns of a voucher ever change (posted -> cancelled,
 * pending -> posted or rejected); its lines never do. A cancelled voucher is
 * undone by a reversal voucher (`reversal_of_id`), so both stay on record.
 *
 * `source_key` is the idempotency key of whatever caused the voucher
 * ('fee_receipt:1234:paid'): unique per school, so a retried listener posts
 * once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vouchers')) {
            Schema::create('vouchers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained();
                // RV · PV · CV · JV · PU · SV
                $table->string('type', 2);
                // 'RV/2026-27/0001'
                $table->string('number', 30);
                $table->date('voucher_date');
                $table->foreignId('party_ledger_id')->nullable()->constrained('ledgers');
                $table->string('narration', 500)->nullable();
                // The debit total (= the credit total). Copied for lists; the
                // lines are the truth.
                $table->decimal('total_amount', 12, 2);
                // posted · pending · rejected · cancelled
                $table->string('status', 10)->default('posted');
                $table->string('source_key', 120)->nullable();
                $table->string('source_type', 40)->nullable();
                $table->unsignedBigInteger('source_id')->nullable();
                $table->foreignId('reversal_of_id')->nullable()->constrained('vouchers');
                $table->dateTime('cancelled_at', 3)->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 200)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('approved_at', 3)->nullable();
                $table->timestamps();

                $table->unique(['school_id', 'number'], 'uq_voucher_number');
                $table->unique(['school_id', 'source_key'], 'uq_voucher_source');
                $table->index(['school_id', 'voucher_date', 'type'], 'idx_vouchers_daybook');
                $table->index(['school_id', 'financial_year_id', 'type'], 'idx_vouchers_year');
                $table->index(['source_type', 'source_id'], 'idx_vouchers_source');
            });
        }

        $checks = [
            'chk_voucher_type' => "type IN ('RV', 'PV', 'CV', 'JV', 'PU', 'SV')",
            'chk_voucher_status' => "status IN ('posted', 'pending', 'rejected', 'cancelled')",
        ];

        foreach ($checks as $name => $check) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'vouchers')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE vouchers ADD CONSTRAINT {$name} CHECK ({$check})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vouchers');
    }
};
