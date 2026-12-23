<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A covering index for the chatbot's ds_fee_dues dataset
 * (App\Services\Chatbot\Query\Datasets\FeeDuesDataset): it sums each
 * demand's ledger amounts, and with (fee_demand_id, amount) that sum is read
 * from the index alone - on a school-sized ledger the query stayed near 3 s
 * of its 5 s limit without it.
 *
 * Only an index is added; no row of the append-only ledger is touched.
 * Resumable: skipped when any index already starts with fee_demand_id,
 * amount (the single-column idx_fee_ledger_demand does not cover amount, so
 * it stays as it is).
 */
return new class extends Migration
{
    private const NAME = 'idx_fee_ledger_demand_amount';

    public function up(): void
    {
        if (! Schema::hasTable('fee_ledger_entries') || $this->covered()) {
            return;
        }

        Schema::table('fee_ledger_entries', function (Blueprint $table) {
            $table->index(['fee_demand_id', 'amount'], self::NAME);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('fee_ledger_entries') && Schema::hasIndex('fee_ledger_entries', self::NAME)) {
            Schema::table('fee_ledger_entries', fn (Blueprint $table) => $table->dropIndex(self::NAME));
        }
    }

    /** Whether an index already leads with fee_demand_id, then amount. */
    private function covered(): bool
    {
        $columns = [];

        foreach (DB::select('SHOW INDEX FROM fee_ledger_entries') as $row) {
            $columns[$row->Key_name][(int) $row->Seq_in_index] = $row->Column_name;
        }

        foreach ($columns as $parts) {
            if (($parts[1] ?? null) === 'fee_demand_id' && ($parts[2] ?? null) === 'amount') {
                return true;
            }
        }

        return false;
    }
};
