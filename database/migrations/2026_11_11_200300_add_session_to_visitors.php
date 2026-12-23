<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The academic session a visit belongs to (owner 2026-11-11: every visit is
 * kept with the school, the session, who wrote it in and when). Written by
 * VisitorService from the visit's date; a visit already in the book gets
 * the session its date falls in.
 *
 * Resumable: the column only if missing, the backfill only where empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('visitors', 'academic_session_id')) {
            Schema::table('visitors', function (Blueprint $table) {
                $table->foreignId('academic_session_id')->nullable()->after('school_id')
                    ->constrained('academic_sessions', indexName: 'fk_visitors_session')->nullOnDelete();
                $table->index(['school_id', 'academic_session_id'], 'idx_visitors_session');
            });
        }

        DB::statement(<<<'SQL'
            UPDATE visitors v
            JOIN academic_sessions s
              ON s.school_id = v.school_id AND v.visited_on BETWEEN s.starts_on AND s.ends_on
            SET v.academic_session_id = s.id
            WHERE v.academic_session_id IS NULL
            SQL);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('visitors', 'academic_session_id')) {
            return;
        }

        Schema::table('visitors', function (Blueprint $table) {
            $table->dropForeign('fk_visitors_session');
            $table->dropIndex('idx_visitors_session');
            $table->dropColumn('academic_session_id');
        });
    }
};
