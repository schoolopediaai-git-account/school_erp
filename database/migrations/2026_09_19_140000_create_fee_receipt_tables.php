<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Receipts, and what each one paid off (M08-09, M08-10, M08-11).
 *
 * A receipt is a **financial document**, not a view of the ledger: it is
 * numbered, printed, handed over, and quoted back to the school months later.
 * So it is stored, never regenerated from whatever the rules happen to say
 * today - which is the whole of M08-18, the test that reprints last month's
 * receipt and expects the same rupee.
 *
 *   - `fee_receipts`       one payment event: number, date, mode, total
 *   - `fee_receipt_lines`  what it cleared, line by line, split into the fee
 *                          and the fine - because that is how a parent reads
 *                          it, and how M10 posts it to two different heads
 *
 * Nothing here is ever deleted. A cancelled receipt keeps its number, gains a
 * reason, and points at the replacement that took its place (M08-11) - a gap
 * in a receipt series is the first thing an auditor asks about.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        // How the money arrived. A school adds its own (ADR-017); these are the
        // ones the counter actually uses.
        $modes = [
            'CASH' => 'Cash',
            'CHEQUE' => 'Cheque',
            'DD' => 'Demand draft',
            'BANK' => 'Bank transfer',
            'UPI' => 'UPI',
            'CARD' => 'Card',
            'ONLINE' => 'Online (gateway)',
        ];

        $rows = [];
        $order = 0;

        foreach ($modes as $code => $name) {
            $rows[] = [
                'school_id' => 0,
                'type' => 'payment_mode',
                'code' => $code,
                'name' => $name,
                'maps_to' => $code,
                'sort_order' => $order += 10,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('lookups')->insertOrIgnore($rows);

        Schema::create('fee_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();

            // "2026-27/00142" - one series for the whole school, restarting
            // each session (FeeRules::RECEIPT_SERIES_PER_SESSION).
            $table->string('receipt_no', 30);
            $table->date('receipt_date');

            $table->foreignId('mode_id')->constrained('lookups');
            // Cheque or DD number, UPI reference, gateway transaction id.
            $table->string('instrument_no', 60)->nullable();
            $table->date('instrument_date')->nullable();
            $table->string('bank_name', 120)->nullable();

            $table->decimal('total_amount', 12, 2);
            // Of that total, how much was late fee. Kept so a day-book can
            // split fee income from fine income without re-deriving it.
            $table->decimal('fine_amount', 12, 2)->default(0);
            // Paid over and above what was owed, held as a credit.
            $table->decimal('advance_amount', 12, 2)->default(0);

            $table->string('remark', 200)->nullable();

            // ISSUED · CANCELLED. Never deleted.
            $table->string('status', 10)->default('ISSUED');
            $table->string('cancel_reason', 200)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('replaced_by_receipt_id')->nullable()->constrained('fee_receipts');

            $table->foreignId('collected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'receipt_no'], 'uq_fee_receipt_no');
            $table->index(['school_id', 'receipt_date'], 'idx_fee_receipts_day');
            $table->index(['school_id', 'student_id'], 'idx_fee_receipts_student');
        });

        Schema::create('fee_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_demand_id')->nullable()->constrained()->nullOnDelete();

            // Frozen at the time, so a reprint reads the same after the head has
            // been renamed or the student has left.
            $table->string('head_name', 80);
            $table->unsignedTinyInteger('instalment_seq')->nullable();
            $table->date('due_date')->nullable();

            $table->decimal('principal_amount', 12, 2)->default(0);
            $table->decimal('fine_amount', 12, 2)->default(0);

            $table->index(['fee_receipt_id'], 'idx_fee_receipt_lines');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_receipt_lines');
        Schema::dropIfExists('fee_receipts');

        DB::table('lookups')->where('type', 'payment_mode')->delete();
    }
};
