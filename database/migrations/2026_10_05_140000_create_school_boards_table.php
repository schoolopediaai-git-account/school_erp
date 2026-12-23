<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A school can teach more than one board (owner, 2026-10-05): School details
 * ticks the boards it offers, and each student is on one of them.
 *
 * The school's main board (schools.board_id / board_code) is untouched - it
 * still decides report cards, TCs and the board rules (ADR-019). This only
 * records which other boards the school also teaches, and which board each
 * student studies under.
 *
 * Each school starts with its main board offered, and every student starts on
 * the school's main board, so nothing is empty on the day this runs.
 *
 * Each step checks before it acts: MySQL cannot roll a half-run migration
 * back, so running it again finishes what an interrupted run began.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->createPivot();
        $this->addStudentColumn();
        $this->seedMainBoards();
        $this->backfillStudents();
    }

    public function down(): void
    {
        if (Schema::hasColumn('students', 'board_id')) {
            Schema::table('students', function (Blueprint $table) {
                $table->dropForeign(['board_id']);
                $table->dropColumn('board_id');
            });
        }

        Schema::dropIfExists('school_boards');
    }

    private function createPivot(): void
    {
        if (Schema::hasTable('school_boards')) {
            return;
        }

        Schema::create('school_boards', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained('schools')->cascadeOnDelete();
            // A value of the 'board' list (Settings -> Lists).
            $table->foreignId('lookup_id')->constrained('lookups');
            $table->timestamps();

            $table->unique(['school_id', 'lookup_id'], 'uq_school_board');
        });
    }

    private function addStudentColumn(): void
    {
        if (Schema::hasColumn('students', 'board_id')) {
            return;
        }

        Schema::table('students', function (Blueprint $table) {
            // The board this student studies under: one the school offers.
            $table->foreignId('board_id')->nullable()->after('board_reg_no')->constrained('lookups');
        });
    }

    /** Every school offers at least its main board. Rows already there are left alone. */
    private function seedMainBoards(): void
    {
        $now = now();

        $rows = DB::table('schools')
            ->whereNotNull('board_id')
            ->get(['id', 'board_id'])
            ->map(fn ($school) => [
                'school_id' => $school->id,
                'lookup_id' => $school->board_id,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->all();

        if ($rows !== []) {
            // The unique pair is what makes a re-run harmless.
            DB::table('school_boards')->insertOrIgnore($rows);
        }
    }

    /** Students on no board yet go on their school's main board. */
    private function backfillStudents(): void
    {
        DB::table('students')
            ->whereNull('board_id')
            ->update([
                'board_id' => DB::raw('(SELECT schools.board_id FROM schools WHERE schools.id = students.school_id)'),
            ]);
    }
};
