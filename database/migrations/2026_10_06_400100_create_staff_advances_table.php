<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A salary advance or loan given to a staff member (payroll design §8,
 * M16-11): how much, from which cash or bank account, and the instalment the
 * monthly salary sheet recovers from a starting month.
 *
 * The amount given never changes (ADR-009). What has been recovered lives in
 * staff_advance_recoveries; the balance is the amount less their sum, never
 * a stored figure. `status` is open (being recovered), closed (nothing left)
 * or cancelled (given by mistake; its voucher reversed).
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('staff_advances')) {
            Schema::create('staff_advances', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
                $table->date('given_on');
                $table->decimal('amount', 12, 2);
                $table->decimal('instalment_amount', 12, 2);
                // The planned number of instalments when it was given; a skipped
                // month or a short recovery makes the real count longer.
                $table->unsignedSmallInteger('instalments');
                $table->unsignedSmallInteger('starts_year');
                $table->unsignedTinyInteger('starts_month');
                $table->foreignId('through_ledger_id')->constrained('ledgers')->restrictOnDelete();
                $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
                // open, closed, cancelled - StaffAdvance::STATUS_*.
                $table->string('status', 10)->default('open');
                $table->string('note', 255)->nullable();
                $table->dateTime('closed_at')->nullable();
                $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 255)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['school_id', 'staff_id', 'status'], 'idx_staff_advances_staff');
            });
        }

        $this->check('chk_staff_advances_status', "status IN ('open','closed','cancelled')");
        $this->check('chk_staff_advances_amount', 'amount > 0 AND instalment_amount > 0 AND instalment_amount <= amount');
        $this->check('chk_staff_advances_month', 'starts_month BETWEEN 1 AND 12');
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_advances');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'staff_advances')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE staff_advances ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};
