<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Subjects by section, per academic session
 * (docs/design/subject-sections-plan.md §11): a session's limits apply to
 * that session only, and a session with no rows teaches every subject of a
 * class in every section, as before.
 *
 * Rows made before this belong to each school's current session (the one
 * marked current, else the latest by start date - the same pick as
 * SchoolContext::defaultSession()).
 *
 * Resumable, step by step (DDL is not transactional, and live gets the same
 * change from docs/design/subject-sections-update.sql):
 *   1. the column, nullable;
 *   2. the backfill; a row of a school with no session at all cannot be
 *      placed and is removed (it limited nothing anybody could see);
 *   3. NOT NULL, then the foreign key;
 *   4. a plain index on class_subject_id, so its foreign key keeps an index
 *      when the old unique key goes;
 *   5. the unique key becomes (academic_session_id, class_subject_id, section_id).
 */
return new class extends Migration
{
    private const TABLE = 'class_subject_sections';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, 'academic_session_id')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('academic_session_id')->nullable()->after('school_id');
            });
        }

        $this->backfill();

        DB::table(self::TABLE)->whereNull('academic_session_id')->delete();

        $column = collect(Schema::getColumns(self::TABLE))->firstWhere('name', 'academic_session_id');

        if ($column !== null && $column['nullable']) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('academic_session_id')->nullable(false)->change();
            });
        }

        if (! $this->hasForeignKeyOn('academic_session_id')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->foreign('academic_session_id')->references('id')->on('academic_sessions')->cascadeOnDelete();
            });
        }

        if (! $this->hasIndex('class_subject_sections_class_subject_id_index')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index('class_subject_id', 'class_subject_sections_class_subject_id_index');
            });
        }

        if ($this->hasIndex('uq_class_subject_sections')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique('uq_class_subject_sections');
            });
        }

        if (! $this->hasIndex('uq_class_subject_sections_session')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['academic_session_id', 'class_subject_id', 'section_id'], 'uq_class_subject_sections_session');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'academic_session_id')) {
            return;
        }

        // Going back keeps one session's rows: the school's current one.
        DB::table(self::TABLE)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('academic_sessions')
                ->whereColumn('academic_sessions.id', self::TABLE.'.academic_session_id')
                ->where('academic_sessions.is_current', true))
            ->delete();

        Schema::table(self::TABLE, function (Blueprint $table) {
            if ($this->hasIndex('uq_class_subject_sections_session')) {
                $table->dropUnique('uq_class_subject_sections_session');
            }
            if (! $this->hasIndex('uq_class_subject_sections')) {
                $table->unique(['class_subject_id', 'section_id'], 'uq_class_subject_sections');
            }
        });

        Schema::table(self::TABLE, function (Blueprint $table) {
            if ($this->hasForeignKeyOn('academic_session_id')) {
                $table->dropForeign(['academic_session_id']);
            }
            if ($this->hasIndex('class_subject_sections_class_subject_id_index')) {
                $table->dropIndex('class_subject_sections_class_subject_id_index');
            }
            $table->dropColumn('academic_session_id');
        });
    }

    /** Each school's current session, the pick SchoolContext::defaultSession() makes. */
    private function backfill(): void
    {
        $schoolIds = DB::table(self::TABLE)->whereNull('academic_session_id')->distinct()->pluck('school_id');

        foreach ($schoolIds as $schoolId) {
            $sessionId = DB::table('academic_sessions')
                ->where('school_id', $schoolId)
                ->orderByDesc('is_current')
                ->orderByDesc('starts_on')
                ->value('id');

            if ($sessionId !== null) {
                DB::table(self::TABLE)
                    ->where('school_id', $schoolId)
                    ->whereNull('academic_session_id')
                    ->update(['academic_session_id' => $sessionId]);
            }
        }
    }

    private function hasIndex(string $name): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->contains(fn (array $index) => $index['name'] === $name);
    }

    private function hasForeignKeyOn(string $column): bool
    {
        return collect(Schema::getForeignKeys(self::TABLE))->contains(fn (array $fk) => $fk['columns'] === [$column]);
    }
};
