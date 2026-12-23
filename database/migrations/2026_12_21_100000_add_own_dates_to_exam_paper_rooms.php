<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admit cards are saved class and section wise (owner, 2026-12-21): each
 * section - and in XI / XII each stream of it - keeps its own date, start
 * and end time for a paper, beside its room. Saving XI-A no longer moves
 * XI-B's dates.
 *
 * own_slot marks a row whose date and times are its own; a row from before
 * (room only) has it off and still prints the class's date (exam_subjects).
 * room may now be empty: a section can have its date without a room.
 *
 * Resumable: every column and index is added only if missing. The same
 * change for the live server is database/updates/admit-card-section-dates-2026-12-21.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_paper_rooms', function (Blueprint $table) {
            if (! Schema::hasColumn('exam_paper_rooms', 'stream_id')) {
                $table->foreignId('stream_id')->nullable()->after('section_id')->constrained('lookups')->nullOnDelete();
            }

            if (! Schema::hasColumn('exam_paper_rooms', 'own_slot')) {
                $table->boolean('own_slot')->default(false)->after('stream_id');
                $table->date('exam_on')->nullable()->after('own_slot');
                $table->time('starts_at')->nullable()->after('exam_on');
                $table->time('ends_at')->nullable()->after('starts_at');
            }
        });

        DB::statement('ALTER TABLE exam_paper_rooms MODIFY room VARCHAR(60) NULL');

        if (! $this->hasIndex('uq_exam_paper_rooms_paper_section_stream')) {
            Schema::table('exam_paper_rooms', function (Blueprint $table) {
                $table->unique(['exam_subject_id', 'section_id', 'stream_id'], 'uq_exam_paper_rooms_paper_section_stream');
            });
        }

        if ($this->hasIndex('uq_exam_paper_rooms_paper_section')) {
            Schema::table('exam_paper_rooms', function (Blueprint $table) {
                $table->dropUnique('uq_exam_paper_rooms_paper_section');
            });
        }
    }

    public function down(): void
    {
        // Columns only: the old unique key would refuse a section's stream rows.
        Schema::table('exam_paper_rooms', function (Blueprint $table) {
            $table->dropColumn(['own_slot', 'exam_on', 'starts_at', 'ends_at']);
        });
    }

    private function hasIndex(string $name): bool
    {
        return collect(Schema::getIndexes('exam_paper_rooms'))->contains(fn (array $index) => $index['name'] === $name);
    }
};
