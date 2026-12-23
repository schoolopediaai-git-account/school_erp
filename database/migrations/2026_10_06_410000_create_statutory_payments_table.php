<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PF, ESI, PT and TDS deposited with the government (M16-12, payroll design
 * §7, §17 Phase 2B). One row per challan: which kind, for which salary month,
 * how much, from which cash or bank ledger, and the voucher that cleared the
 * payable (Dr <kind>_payable, Cr cash/bank).
 *
 * Append-only (ADR-009): a wrong deposit is reversed - its voucher cancelled
 * and the row marked reversed with who, when and why - never edited or
 * deleted. The model refuses anything else.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    private const CHECKS = [
        'chk_statutory_payments_kind' => "kind IN ('PF','ESI','PT','TDS')",
        'chk_statutory_payments_status' => "status IN ('posted','reversed')",
        'chk_statutory_payments_amount' => 'amount > 0',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('statutory_payments')) {
            $this->create();
        }

        foreach (self::CHECKS as $name => $rule) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'statutory_payments')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE statutory_payments ADD CONSTRAINT {$name} CHECK ({$rule})");
            }
        }
    }

    private function create(): void
    {
        Schema::create('statutory_payments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // PF, ESI, PT, TDS - StatutoryPayment::KINDS.
            $table->string('kind', 4);
            // The salary month the deposit is for, not the day it was made.
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('amount', 12, 2);
            $table->date('paid_on');
            $table->foreignId('through_ledger_id')->constrained('ledgers')->restrictOnDelete();
            // Challan number, CIN, TRRN - whatever the portal gave.
            $table->string('challan_no', 60)->nullable();
            $table->string('note', 255)->nullable();
            // Set when the deposit was more than the balance due, which needs a note.
            $table->boolean('exceeds_due')->default(false);
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            // posted, reversed - StatutoryPayment::STATUS_*.
            $table->string('status', 10)->default('posted');
            $table->foreignId('reversal_voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reversed_at')->nullable();
            $table->string('reversal_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['school_id', 'year', 'month', 'kind'], 'idx_statutory_payments_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statutory_payments');
    }
};
