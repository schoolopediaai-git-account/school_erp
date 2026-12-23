<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every id that points at a school's own rows carries a foreign key (owner,
 * 2026-10-25). The three tables that still had plain ids:
 *
 *   - activity_logs: user_id, school_id, academic_session_id. ON DELETE SET
 *     NULL, never CASCADE - the log outlives the row; the name and label are
 *     copied in. Polymorphic subject_id stays a plain id.
 *   - stock_handover_dues: fee_head_id, fee_receipt_id. SET NULL - the due
 *     keeps fee_receipt_no as text.
 *   - notice_recipients: the one recipient_id that pointed into three tables
 *     becomes role_id, staff_id and student_id, one per kind, each with its
 *     own key. recipient_type still says which one is set. SET NULL - a
 *     removed reader matches nobody, as before.
 *
 * Common lists that every school shares (lookups and districts with
 * school_id 0) stay without a key on school_id.
 *
 * An id that points at nothing is set to NULL before its key is added;
 * nothing is deleted. Resumable: every step checks first (MariaDB cannot roll
 * back DDL).
 */
return new class extends Migration
{
    private const KEYS = [
        'activity_logs' => ['user_id' => 'users', 'school_id' => 'schools', 'academic_session_id' => 'academic_sessions'],
        'stock_handover_dues' => ['fee_head_id' => 'fee_heads', 'fee_receipt_id' => 'fee_receipts'],
        'notice_recipients' => ['role_id' => 'roles', 'staff_id' => 'staff', 'student_id' => 'students'],
    ];

    private const READER_COLUMNS = ['ROLE' => 'role_id', 'STAFF' => 'staff_id', 'STUDENT' => 'student_id'];

    public function up(): void
    {
        $this->splitNoticeRecipients();

        foreach (self::KEYS as $table => $keys) {
            foreach ($keys as $column => $parent) {
                if ($this->hasForeignKey($table, $column)) {
                    continue;
                }

                DB::table($table)->whereNotNull($column)
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from($parent)->whereColumn("$parent.id", "$table.$column"))
                    ->update([$column => null]);

                Schema::table($table, fn (Blueprint $t) => $t->foreign($column)->references('id')->on($parent)->nullOnDelete());
            }
        }
    }

    public function down(): void
    {
        foreach (self::KEYS as $table => $keys) {
            foreach (array_keys($keys) as $column) {
                if ($this->hasForeignKey($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropForeign([$column]));
                }
            }
        }

        if (! Schema::hasColumn('notice_recipients', 'recipient_id')) {
            Schema::table('notice_recipients', fn (Blueprint $t) => $t->unsignedBigInteger('recipient_id')->nullable()->after('recipient_type'));
        }

        foreach (self::READER_COLUMNS as $type => $column) {
            if (Schema::hasColumn('notice_recipients', $column)) {
                DB::table('notice_recipients')->where('recipient_type', $type)->update(['recipient_id' => DB::raw("`$column`")]);
            }
        }

        // A reader removed while the keys were on has no id left to give back.
        DB::table('notice_recipients')->whereNull('recipient_id')->update(['recipient_id' => 0]);

        if (! Schema::hasIndex('notice_recipients', 'uq_notice_recipients_reader')) {
            Schema::table('notice_recipients', function (Blueprint $t) {
                $t->unsignedBigInteger('recipient_id')->nullable(false)->change();
                $t->unique(['notice_id', 'recipient_type', 'recipient_id'], 'uq_notice_recipients_reader');
                $t->index(['recipient_type', 'recipient_id'], 'idx_notice_recipients_reader');
            });
        }

        foreach (self::READER_COLUMNS as $column) {
            if (Schema::hasIndex('notice_recipients', "uq_notice_recipients_$column")) {
                Schema::table('notice_recipients', fn (Blueprint $t) => $t->dropUnique("uq_notice_recipients_$column"));
            }
            if (Schema::hasColumn('notice_recipients', $column)) {
                Schema::table('notice_recipients', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }

    /** recipient_id -> role_id / staff_id / student_id, then recipient_id goes. */
    private function splitNoticeRecipients(): void
    {
        $after = 'recipient_type';
        foreach (self::READER_COLUMNS as $column) {
            if (! Schema::hasColumn('notice_recipients', $column)) {
                Schema::table('notice_recipients', fn (Blueprint $t) => $t->unsignedBigInteger($column)->nullable()->after($after));
            }
            $after = $column;
        }

        if (Schema::hasColumn('notice_recipients', 'recipient_id')) {
            foreach (self::READER_COLUMNS as $type => $column) {
                DB::table('notice_recipients')->where('recipient_type', $type)->whereNull($column)
                    ->update([$column => DB::raw('`recipient_id`')]);
            }
        }

        // One reader once per notice. NULLs do not collide, so each kind
        // only counts on its own column. Made before the old key goes: the
        // notice_id foreign key needs an index that starts with notice_id.
        foreach (self::READER_COLUMNS as $column) {
            if (! Schema::hasIndex('notice_recipients', "uq_notice_recipients_$column")) {
                Schema::table('notice_recipients', fn (Blueprint $t) => $t->unique(['notice_id', $column], "uq_notice_recipients_$column"));
            }
        }

        foreach (['uq_notice_recipients_reader', 'idx_notice_recipients_reader'] as $index) {
            if (Schema::hasIndex('notice_recipients', $index)) {
                Schema::table('notice_recipients', fn (Blueprint $t) => $t->dropIndex($index));
            }
        }

        if (Schema::hasColumn('notice_recipients', 'recipient_id')) {
            Schema::table('notice_recipients', fn (Blueprint $t) => $t->dropColumn('recipient_id'));
        }
    }

    private function hasForeignKey(string $table, string $column): bool
    {
        foreach (Schema::getForeignKeys($table) as $fk) {
            if ($fk['columns'] === [$column]) {
                return true;
            }
        }

        return false;
    }
};
