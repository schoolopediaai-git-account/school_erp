<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sections per academic session (docs/design/sections-per-session-plan.md):
 * which sections a class runs, with their capacity and home room, belongs to
 * one session. The ERP adds, edits and shows the session picked in the top bar.
 *
 * Rows made before this are copied into every session of their school, so no
 * session loses a section; the original row goes to the school's default
 * session. A (class, section) an enrollment of a session uses but that is
 * missing for it is added switched off, so old records still resolve.
 *
 * Resumable, step by step (DDL is not transactional, and live gets the same
 * change from docs/design/sections-per-session-update.sql):
 *   1. the column, nullable;
 *   2. a plain index on school_class_id, so its foreign key keeps an index
 *      when the old unique key goes;
 *   3. the unique key becomes (academic_session_id, school_class_id, section_id);
 *   4. the backfill; a row of a school with no session is removed;
 *   5. NOT NULL, then the foreign key.
 */
return new class extends Migration
{
    private const TABLE = 'school_class_section';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'academic_session_id')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('academic_session_id')->nullable()->after('school_id');
            });
        }

        if (! $this->hasIndex('school_class_section_school_class_id_index')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index('school_class_id', 'school_class_section_school_class_id_index');
            });
        }

        if ($this->hasIndex('uq_class_section')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique('uq_class_section');
            });
        }

        if (! $this->hasIndex('uq_class_section_session')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['academic_session_id', 'school_class_id', 'section_id'], 'uq_class_section_session');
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
    }

    public function down(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'academic_session_id')) {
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
            if ($this->hasForeignKeyOn('academic_session_id')) {
                $table->dropForeign(['academic_session_id']);
            }
            if ($this->hasIndex('uq_class_section_session')) {
                $table->dropUnique('uq_class_section_session');
            }
            if (! $this->hasIndex('uq_class_section')) {
                $table->unique(['school_class_id', 'section_id'], 'uq_class_section');
            }
        });

        Schema::table(self::TABLE, function (Blueprint $table) {
            if ($this->hasIndex('school_class_section_school_class_id_index')) {
                $table->dropIndex('school_class_section_school_class_id_index');
            }
            $table->dropColumn('academic_session_id');
        });
    }

    private function backfill(): void
    {
        $now = now();

        foreach (DB::table(self::TABLE)->whereNull('academic_session_id')->orderBy('id')->get() as $row) {
            $sessions = DB::table('academic_sessions')
                ->where('school_id', $row->school_id)
                ->orderByDesc('is_current')
                ->orderByDesc('starts_on')
                ->pluck('id');

            if ($sessions->isEmpty()) {
                continue;
            }

            // The original row goes to the default session; the others get copies.
            DB::table(self::TABLE)->where('id', $row->id)->update(['academic_session_id' => $sessions->first()]);

            $copies = $sessions->slice(1)->map(fn ($sessionId) => [
                'school_id' => $row->school_id,
                'academic_session_id' => $sessionId,
                'school_class_id' => $row->school_class_id,
                'section_id' => $row->section_id,
                'capacity' => $row->capacity,
                'room_id' => $row->room_id,
                'is_active' => $row->is_active,
                'created_at' => $row->created_at ?? $now,
                'updated_at' => $now,
            ])->values()->all();

            if ($copies !== []) {
                DB::table(self::TABLE)->insertOrIgnore($copies);
            }
        }

        // Old records still resolve: a section an enrollment of a session uses
        // is there for that session, switched off when it was not running.
        $used = DB::table('enrollments')
            ->whereNotNull('section_id')
            ->whereNotNull('school_class_id')
            ->select('school_id', 'academic_session_id', 'school_class_id', 'section_id')
            ->distinct()
            ->get();

        foreach ($used->chunk(500) as $chunk) {
            DB::table(self::TABLE)->insertOrIgnore($chunk->map(fn ($r) => [
                'school_id' => $r->school_id,
                'academic_session_id' => $r->academic_session_id,
                'school_class_id' => $r->school_class_id,
                'section_id' => $r->section_id,
                'is_active' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all());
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
