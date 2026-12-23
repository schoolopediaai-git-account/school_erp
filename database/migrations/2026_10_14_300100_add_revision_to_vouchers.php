<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alter keeps the voucher number (M10-69, Tally plan §4.3).
 *
 * An Alter never edits a voucher (ADR-009). It cancels the original with a
 * reversal and posts the corrected voucher - and all three carry the same
 * visible number, told apart by `revision`:
 *
 *   PV/2026-27/0042  rev 0  the original      (status cancelled)
 *   PV/2026-27/0042  rev 1  its reversal      (reversal_of_id -> rev 0)
 *   PV/2026-27/0042  rev 2  the altered one   (altered_from_id -> rev 0)
 *
 * So the unique key becomes (school_id, number, revision), and an Alter
 * takes no new number from the series. `altered_from_id` links the corrected
 * voucher to the one it replaced; voucher_edit_logs keeps who, when, and the
 * old and new values.
 *
 * Resumable: every step checks before it acts. The new unique index is added
 * before the old one is dropped, so the school_id foreign key always has an
 * index to stand on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vouchers', 'revision')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->unsignedSmallInteger('revision')->default(0)->after('number');
            });
        }

        if (! Schema::hasColumn('vouchers', 'altered_from_id')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->foreignId('altered_from_id')->nullable()->after('reversal_of_id')->constrained('vouchers');
            });
        }

        if (! $this->hasIndex('uq_voucher_number_rev')) {
            DB::statement('ALTER TABLE vouchers ADD UNIQUE INDEX uq_voucher_number_rev (school_id, number, revision)');
        }

        if ($this->hasIndex('uq_voucher_number')) {
            DB::statement('ALTER TABLE vouchers DROP INDEX uq_voucher_number');
        }
    }

    public function down(): void
    {
        if (! $this->hasIndex('uq_voucher_number')) {
            DB::statement('ALTER TABLE vouchers ADD UNIQUE INDEX uq_voucher_number (school_id, number)');
        }

        if ($this->hasIndex('uq_voucher_number_rev')) {
            DB::statement('ALTER TABLE vouchers DROP INDEX uq_voucher_number_rev');
        }

        if (Schema::hasColumn('vouchers', 'altered_from_id')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->dropConstrainedForeignId('altered_from_id');
            });
        }

        if (Schema::hasColumn('vouchers', 'revision')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->dropColumn('revision');
            });
        }
    }

    private function hasIndex(string $name): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'vouchers')
            ->where('INDEX_NAME', $name)
            ->exists();
    }
};
