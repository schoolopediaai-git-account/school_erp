<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cheque register (M10-22, plan §5.3): cheques received (fee receipts and
 * other income) and issued, from in hand through deposited to cleared or
 * bounced.
 *
 * The money is in the voucher (`voucher_id`); a bounce reverses that voucher -
 * for a fee cheque by cancelling the fee receipt, which reverses its voucher
 * in turn.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cheques')) {
            Schema::create('cheques', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                // received | issued
                $table->string('direction', 10);
                // Null until somebody types it: a fee cheque is registered
                // from the receipt event, which does not carry the number.
                $table->string('instrument_no', 30)->nullable();
                $table->string('bank_name', 120)->nullable();
                $table->date('instrument_date');
                $table->decimal('amount', 12, 2);
                // Who gave or got the cheque, in words.
                $table->string('party', 150)->nullable();
                // in_hand | deposited | cleared | bounced | cancelled
                $table->string('status', 10)->default('in_hand');
                // The receipt or payment voucher the cheque paid.
                $table->foreignId('voucher_id')->nullable()->constrained('vouchers');
                $table->foreignId('fee_receipt_id')->nullable()->constrained('fee_receipts');
                $table->date('deposited_on')->nullable();
                $table->date('cleared_on')->nullable();
                $table->date('bounced_on')->nullable();
                $table->string('bounce_reason', 200)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users');
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                // One register row per fee receipt (the listener may be retried).
                $table->unique(['school_id', 'fee_receipt_id'], 'uq_cheques_fee_receipt');
                $table->index(['school_id', 'status', 'instrument_date'], 'idx_cheques_status');
            });
        }

        foreach ([
            'chk_cheque_direction' => "direction IN ('received', 'issued')",
            'chk_cheque_status' => "status IN ('in_hand', 'deposited', 'cleared', 'bounced', 'cancelled')",
            'chk_cheque_amount' => 'amount > 0',
        ] as $name => $rule) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'cheques')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE cheques ADD CONSTRAINT {$name} CHECK ({$rule})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cheques');
    }
};
