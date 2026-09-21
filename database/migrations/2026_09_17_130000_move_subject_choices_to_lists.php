<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every choice on the subject form becomes a list the school manages
 * (Settings -> Lists), the way subject kinds already are.
 *
 *   - report_card_part   the parts of the report card. CBSE has two; ICSE has
 *                        groups; a private school has whatever it prints.
 *   - subject_source     whose subject it is: the board's or the school's own.
 *   - subject_exam_type  how it is examined: theory, practical, both.
 *   - subject_result     how its result is recorded: marks, grade, marks -> grade.
 *
 * Each value the school adds says which built-in behaviour it has
 * (`lookups.maps_to`), and the subject keeps that behaviour code in the column
 * the code already branches on (`source`, `type`, `result_as`), next to the id
 * of the school's value. A subject kind now maps to a report card part, and
 * `category` holds that part's code.
 *
 * `lookups.board_code` adds a board tier to the national rows: a row with a
 * board is offered only to schools of that board, so an ICSE school sees its
 * groups without a CBSE school seeing them too.
 */
return new class extends Migration
{
    /** @var array<string, list<array{0: string, 1: string, 2: string, 3?: string}>> type => [code, name, maps_to, board] */
    private const ROWS = [
        'report_card_part' => [
            ['SCHOLASTIC', 'Scholastic', 'MARKS'],
            ['CO_SCHOLASTIC', 'Co-scholastic', 'GRADE'],
            ['ICSE_GROUP_1', 'Group I', 'MARKS', 'ICSE'],
            ['ICSE_GROUP_2', 'Group II', 'MARKS', 'ICSE'],
            ['ICSE_GROUP_3', 'Group III', 'MARKS', 'ICSE'],
            ['ICSE_SUPW', 'SUPW and Community Service', 'GRADE', 'ICSE'],
        ],
        'subject_kind' => [
            ['ICSE_GROUP_1', 'Group I (compulsory)', 'ICSE_GROUP_1', 'ICSE'],
            ['ICSE_GROUP_2', 'Group II (elective)', 'ICSE_GROUP_2', 'ICSE'],
            ['ICSE_GROUP_3', 'Group III (elective)', 'ICSE_GROUP_3', 'ICSE'],
            ['ICSE_SUPW', 'SUPW and Community Service', 'ICSE_SUPW', 'ICSE'],
        ],
        'subject_source' => [
            ['BOARD', 'Board subject', 'BOARD'],
            ['SCHOOL', 'School’s own', 'SCHOOL'],
        ],
        'subject_exam_type' => [
            ['THEORY', 'Theory only', 'THEORY'],
            ['PRACTICAL', 'Practical only', 'PRACTICAL'],
            ['BOTH', 'Theory and practical', 'BOTH'],
        ],
        'subject_result' => [
            ['MARKS', 'Marks', 'MARKS'],
            ['GRADE', 'Grade', 'GRADE'],
            ['MARKS_TO_GRADE', 'Marks → grade', 'MARKS_TO_GRADE'],
        ],
    ];

    /** subjects column holding the id => [list, behaviour column it sits beside] */
    private const COLUMNS = [
        'source_id' => ['subject_source', 'source'],
        'exam_type_id' => ['subject_exam_type', 'type'],
        'result_id' => ['subject_result', 'result_as'],
    ];

    public function up(): void
    {
        Schema::table('lookups', function (Blueprint $table) {
            // Null: every school. Set: only schools of that board.
            $table->string('board_code', 20)->nullable()->after('school_id');
        });

        $now = now();

        foreach (self::ROWS as $type => $rows) {
            // After the rows already there - the two built-in kinds are 10 and 20.
            $order = (int) DB::table('lookups')->where(['school_id' => 0, 'type' => $type])->max('sort_order');

            foreach ($rows as $row) {
                DB::table('lookups')->insertOrIgnore([
                    'school_id' => 0,
                    'board_code' => $row[3] ?? null,
                    'type' => $type,
                    'code' => $row[0],
                    'name' => $row[1],
                    'maps_to' => $row[2],
                    'sort_order' => $order += 10,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        Schema::table('subjects', function (Blueprint $table) {
            $table->foreignId('source_id')->nullable()->after('source')->constrained('lookups');
            $table->foreignId('exam_type_id')->nullable()->after('type')->constrained('lookups');
            $table->foreignId('result_id')->nullable()->after('result_as')->constrained('lookups');
        });

        // Every existing subject holds the built-in value named like its code.
        foreach (self::COLUMNS as $column => [$type, $behaviour]) {
            foreach (DB::table('lookups')->where(['school_id' => 0, 'type' => $type])->pluck('id', 'code') as $code => $id) {
                DB::table('subjects')->where($behaviour, $code)->whereNull($column)->update([$column => $id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            foreach (array_keys(self::COLUMNS) as $column) {
                $table->dropConstrainedForeignId($column);
            }
        });

        DB::table('lookups')->whereIn('type', ['report_card_part', 'subject_source', 'subject_exam_type', 'subject_result'])->delete();
        DB::table('lookups')->where('type', 'subject_kind')->whereNotNull('board_code')->delete();

        Schema::table('lookups', function (Blueprint $table) {
            $table->dropColumn('board_code');
        });
    }
};
