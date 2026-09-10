<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The student's vocabularies become foreign keys into `lookups` (ADR-017), and
 * `board_code` leaves the student entirely.
 *
 * The board is a property of the school, not of each child in it (ADR-019).
 * Storing it on every student is the same mistake `enrollments.class_code` was:
 * two answers to one question, and one of them goes stale.
 *
 * Columns hold ids; the model, the form and the API keep speaking codes.
 */
return new class extends Migration
{
    /** virtual attribute => [lookup type, new column, old column, required] */
    private const MOVES = [
        ['gender', 'gender_id', 'gender', true],
        ['category', 'category_id', 'category_code', true],
        ['religion', 'religion_id', 'religion_code', false],
        ['mother_tongue', 'mother_tongue_id', 'mother_tongue_code', false],
        ['blood_group', 'blood_group_id', 'blood_group', false],
        ['nationality', 'nationality_id', 'nationality', false],
        ['relationship', 'emergency_relationship_id', 'emergency_relationship', false],
    ];

    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            foreach (self::MOVES as [$type, $new]) {
                $table->foreignId($new)->nullable()->after('last_name')->constrained('lookups');
            }
        });

        // Backfill by code. Nationality was stored as a name ("Indian"), so it
        // matches on the label as well as the code.
        foreach (self::MOVES as [$type, $new, $old]) {
            DB::statement(
                "UPDATE students s JOIN lookups l ON l.type = ? AND (l.code = s.{$old} OR l.name = s.{$old})
                 SET s.{$new} = l.id",
                [$type],
            );
        }

        // Anything left unmatched is a value the catalogue does not know about,
        // and a required column must not be quietly empty.
        foreach (self::MOVES as [$type, $new, $old, $required]) {
            if (! $required) {
                continue;
            }

            $orphans = DB::table('students')->whereNull($new)->count();

            if ($orphans > 0) {
                throw new RuntimeException("{$orphans} students carry a {$type} the catalogue does not have - seed it first.");
            }

            DB::statement("ALTER TABLE students MODIFY {$new} BIGINT UNSIGNED NOT NULL");
        }

        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(array_column(self::MOVES, 2));
            $table->dropColumn('board_code');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('gender', 1)->after('dob');
            $table->string('blood_group', 5)->nullable()->after('gender');
            $table->string('nationality', 40)->default('Indian')->after('blood_group');
            $table->string('religion_code', 10)->nullable()->after('nationality');
            $table->string('category_code', 10)->nullable()->after('religion_code');
            $table->string('mother_tongue_code', 10)->nullable()->after('category_code');
            $table->string('emergency_relationship', 20)->nullable();
            $table->string('board_code', 20)->default('CBSE');
        });

        foreach (self::MOVES as [$type, $new, $old]) {
            DB::statement("UPDATE students s JOIN lookups l ON l.id = s.{$new} SET s.{$old} = l.code");
        }

        Schema::table('students', function (Blueprint $table) {
            foreach (self::MOVES as [$type, $new]) {
                $table->dropForeign([$new]);
                $table->dropColumn($new);
            }
        });
    }
};
