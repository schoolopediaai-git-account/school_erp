<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The school's bank account a fee was paid into (owner, 2026-10-15: "konsa
 * account main fees jama ho raha hai pata chale").
 *
 * The account is a bank ledger - Accounts -> Bank Accounts, where its bank,
 * account number, IFSC and branch are kept - linked by id. `bank_id` stays
 * what it was: the bank a cheque or DD is drawn on, for the cheque register.
 *
 * Null on a cash receipt and on every receipt before this; their voucher
 * went to the payment mode's ledger, as it still does when none is picked.
 *
 * Idempotent (hasColumn). The live server gets the same as
 * database/updates/fee-deposit-account-2026-10-15.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fee_receipts', 'deposit_ledger_id')) {
            Schema::table('fee_receipts', function (Blueprint $table) {
                $table->foreignId('deposit_ledger_id')->nullable()->after('bank_id')
                    ->constrained('ledgers')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_receipts', 'deposit_ledger_id')) {
            Schema::table('fee_receipts', function (Blueprint $table) {
                $table->dropConstrainedForeignId('deposit_ledger_id');
            });
        }
    }
};
