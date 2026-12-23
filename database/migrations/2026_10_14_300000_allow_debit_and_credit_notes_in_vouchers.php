<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Debit Note (DN) and Credit Note (CN) voucher types (M10-70, Tally plan §4.4).
 *
 * Widens the chk_voucher_type CHECK constraint. Resumable: when the
 * constraint already allows 'DN' it is left alone, so a half-run deploy can
 * simply run again. DDL is not transactional, so the drop and the add are
 * two statements; between them the table has no type check at all, which is
 * harmless for the instant it lasts (PostingService checks the type too).
 */
return new class extends Migration
{
    private const WIDE = "type IN ('RV', 'PV', 'CV', 'JV', 'PU', 'SV', 'DN', 'CN')";

    private const NARROW = "type IN ('RV', 'PV', 'CV', 'JV', 'PU', 'SV')";

    public function up(): void
    {
        $clause = $this->clause();

        if ($clause !== null && str_contains($clause, "'DN'")) {
            return;
        }

        $this->replace($clause !== null, self::WIDE);
    }

    public function down(): void
    {
        // Refused while a DN or CN exists: the narrow check would not hold.
        if (DB::table('vouchers')->whereIn('type', ['DN', 'CN'])->exists()) {
            throw new RuntimeException('Debit or credit notes exist; the voucher type check cannot be narrowed.');
        }

        $clause = $this->clause();

        if ($clause !== null && ! str_contains($clause, "'DN'")) {
            return;
        }

        $this->replace($clause !== null, self::NARROW);
    }

    private function replace(bool $exists, string $check): void
    {
        if ($exists) {
            DB::statement('ALTER TABLE vouchers DROP CONSTRAINT chk_voucher_type');
        }

        DB::statement("ALTER TABLE vouchers ADD CONSTRAINT chk_voucher_type CHECK ({$check})");
    }

    /** The constraint's clause as the server keeps it, or null when it is missing. */
    private function clause(): ?string
    {
        $row = DB::table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('CONSTRAINT_NAME', 'chk_voucher_type')
            ->first(['CHECK_CLAUSE']);

        return $row === null ? null : (string) $row->CHECK_CLAUSE;
    }
};
