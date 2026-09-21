<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exam kind and term, and room kind, become list values.
 *
 * `exams.kind` stays as the built-in behaviour (a unit or periodic test is
 * what marks are carried from), beside the school's value in `kind_id`. The
 * term number becomes a list row ("Term 1"). A room's kind - and the kind a
 * subject asks for - is matched value to value by the timetable generator, so
 * both hold the list row's id and lose their text.
 *
 * Each step checks before it acts, so an interrupted run can be finished.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exams', 'kind_id')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->foreignId('kind_id')->nullable()->after('kind')->constrained('lookups');
                $table->foreignId('term_id')->nullable()->after('term')->constrained('lookups');
            });

            LookupBackfill::column('exams', 'kind', 'exam_kind', 'kind_id');

            foreach (DB::table('exams')->whereNotNull('term')->select('term', 'school_id')->distinct()->get() as $row) {
                DB::table('exams')->where(['term' => $row->term, 'school_id' => $row->school_id])->update([
                    'term_id' => LookupBackfill::idFor('exam_term', 'TERM_'.$row->term, (int) $row->school_id),
                ]);
            }

            Schema::table('exams', fn (Blueprint $table) => $table->dropColumn('term'));
        }

        if (Schema::hasColumn('rooms', 'kind')) {
            if (! Schema::hasColumn('rooms', 'kind_id')) {
                Schema::table('rooms', function (Blueprint $table) {
                    $table->foreignId('kind_id')->nullable()->after('kind')->constrained('lookups');
                });
            }
            LookupBackfill::column('rooms', 'kind', 'room_kind', 'kind_id');
            Schema::table('rooms', fn (Blueprint $table) => $table->dropColumn('kind'));
        }

        if (Schema::hasColumn('class_subject', 'room_kind')) {
            if (! Schema::hasColumn('class_subject', 'room_kind_id')) {
                Schema::table('class_subject', function (Blueprint $table) {
                    $table->foreignId('room_kind_id')->nullable()->after('room_kind')->constrained('lookups');
                });
            }
            LookupBackfill::column('class_subject', 'room_kind', 'room_kind', 'room_kind_id');
            Schema::table('class_subject', fn (Blueprint $table) => $table->dropColumn('room_kind'));
        }
    }

    public function down(): void
    {
        Schema::table('class_subject', function (Blueprint $table) {
            $table->string('room_kind', 16)->nullable()->after('room_kind_id');
        });
        DB::table('class_subject')->join('lookups', 'lookups.id', '=', 'class_subject.room_kind_id')
            ->update(['class_subject.room_kind' => DB::raw('lookups.code')]);
        Schema::table('class_subject', fn (Blueprint $table) => $table->dropConstrainedForeignId('room_kind_id'));

        Schema::table('rooms', function (Blueprint $table) {
            $table->string('kind', 16)->default('CLASSROOM')->after('kind_id');
        });
        DB::table('rooms')->join('lookups', 'lookups.id', '=', 'rooms.kind_id')
            ->update(['rooms.kind' => DB::raw('COALESCE(lookups.maps_to, lookups.code)')]);
        Schema::table('rooms', fn (Blueprint $table) => $table->dropConstrainedForeignId('kind_id'));

        Schema::table('exams', function (Blueprint $table) {
            $table->unsignedTinyInteger('term')->nullable()->after('term_id');
        });
        DB::table('exams')->join('lookups', 'lookups.id', '=', 'exams.term_id')
            ->where('lookups.code', 'like', 'TERM\\_%')
            ->update(['exams.term' => DB::raw('CAST(SUBSTRING(lookups.code, 6) AS UNSIGNED)')]);
        Schema::table('exams', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kind_id');
            $table->dropConstrainedForeignId('term_id');
        });
    }
};
