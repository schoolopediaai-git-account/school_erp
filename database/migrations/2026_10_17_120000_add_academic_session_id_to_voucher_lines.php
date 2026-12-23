<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which academic session's RTE claim a receipt line pays (RTE claims plan,
 * docs/design/rte-claim-received-plan.md §2, owner: B).
 *
 * Set on a Receipt line on the "RTE fee income" ledger, where the accountant
 * picks "RTE claim for session"; null on every other line and on every RTE
 * receipt entered before this. A reversal copies it from the line it
 * reverses, so a cancelled receipt nets to zero for its session.
 *
 * Accounts only keeps the id; Student fees -> RTE claims reads the totals
 * through App\Services\Accounts\RteReceiptQuery.
 *
 * Idempotent (hasColumn / index guards): MariaDB cannot roll back DDL, so a
 * half-run migration must be safe to run again.
 */
return new class extends Migration
{
    private const INDEX = 'voucher_lines_school_id_academic_session_id_index';

    public function up(): void
    {
        if (! Schema::hasColumn('voucher_lines', 'academic_session_id')) {
            Schema::table('voucher_lines', function (Blueprint $table) {
                $table->unsignedBigInteger('academic_session_id')->nullable()->after('ledger_id');
            });
        }

        if (! $this->hasForeignKey()) {
            Schema::table('voucher_lines', function (Blueprint $table) {
                $table->foreign('academic_session_id')->references('id')->on('academic_sessions')->nullOnDelete();
            });
        }

        if (! Schema::hasIndex('voucher_lines', self::INDEX)) {
            Schema::table('voucher_lines', function (Blueprint $table) {
                $table->index(['school_id', 'academic_session_id'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('voucher_lines', 'academic_session_id')) {
            return;
        }

        if ($this->hasForeignKey()) {
            Schema::table('voucher_lines', function (Blueprint $table) {
                $table->dropForeign(['academic_session_id']);
            });
        }

        if (Schema::hasIndex('voucher_lines', self::INDEX)) {
            Schema::table('voucher_lines', function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }

        Schema::table('voucher_lines', function (Blueprint $table) {
            $table->dropColumn('academic_session_id');
        });
    }

    private function hasForeignKey(): bool
    {
        foreach (Schema::getForeignKeys('voucher_lines') as $fk) {
            if ($fk['columns'] === ['academic_session_id']) {
                return true;
            }
        }

        return false;
    }
};
