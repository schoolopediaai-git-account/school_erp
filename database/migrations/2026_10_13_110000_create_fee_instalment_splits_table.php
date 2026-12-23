<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A quarter paid month by month, for one student (owner, 2026-10-13).
 *
 * The school lets one parent pay Jul-Sep as July, August and September. The
 * quarter's bill line is not edited or deleted (the ledger is append-only):
 * what is still owed on it is moved off with an adjustment, and the line
 * becomes SPLIT; the monthly lines are new demands that point back at it.
 *
 *   - `fee_instalment_splits`     one row per "make it monthly": whose, from
 *                                 which instalment, who did it, why, and when
 *                                 it was put back to quarterly.
 *   - `fee_demands.split_part`    which month of the quarter (1, 2, 3); 0 on
 *                                 every ordinary line.
 *   - `fee_demands.split_from_id` the quarter's line a monthly line came from.
 *   - `fee_demands.fee_instalment_split_id`  the split that made it.
 *
 * The unique key gains `split_part`, so a quarter and its months sit on the
 * same assignment, head and instalment. The new key is added before the old
 * one is dropped: the foreign key on fee_assignment_id needs an index.
 *
 * Resumable: every step checks before it acts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fee_instalment_splits')) {
            Schema::create('fee_instalment_splits', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
                $table->foreignId('student_id')->constrained()->cascadeOnDelete();
                $table->unsignedTinyInteger('from_seq');
                $table->string('note', 200);
                $table->foreignId('split_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('undone_at')->nullable();
                $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['school_id', 'student_id', 'academic_session_id'], 'idx_fee_splits_student');
            });
        }

        if (! Schema::hasColumn('fee_demands', 'split_part')) {
            Schema::table('fee_demands', function (Blueprint $table) {
                $table->unsignedTinyInteger('split_part')->default(0)->after('instalment_seq');
            });
        }

        if (! Schema::hasColumn('fee_demands', 'split_from_id')) {
            Schema::table('fee_demands', function (Blueprint $table) {
                $table->unsignedBigInteger('split_from_id')->nullable()->after('split_part');
                $table->foreign('split_from_id', 'fk_fee_demands_split_from')->references('id')->on('fee_demands')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('fee_demands', 'fee_instalment_split_id')) {
            Schema::table('fee_demands', function (Blueprint $table) {
                $table->unsignedBigInteger('fee_instalment_split_id')->nullable()->after('split_from_id');
                $table->foreign('fee_instalment_split_id', 'fk_fee_demands_split')->references('id')->on('fee_instalment_splits')->nullOnDelete();
            });
        }

        if (! $this->hasIndex('fee_demands', 'uq_fee_demand_part')) {
            Schema::table('fee_demands', function (Blueprint $table) {
                $table->unique(['fee_assignment_id', 'fee_head_id', 'instalment_seq', 'split_part'], 'uq_fee_demand_part');
            });
        }

        if ($this->hasIndex('fee_demands', 'uq_fee_demand')) {
            Schema::table('fee_demands', fn (Blueprint $table) => $table->dropUnique('uq_fee_demand'));
        }
    }

    public function down(): void
    {
        if (! $this->hasIndex('fee_demands', 'uq_fee_demand')) {
            Schema::table('fee_demands', function (Blueprint $table) {
                $table->unique(['fee_assignment_id', 'fee_head_id', 'instalment_seq'], 'uq_fee_demand');
            });
        }

        if ($this->hasIndex('fee_demands', 'uq_fee_demand_part')) {
            Schema::table('fee_demands', fn (Blueprint $table) => $table->dropUnique('uq_fee_demand_part'));
        }

        if (Schema::hasColumn('fee_demands', 'fee_instalment_split_id')) {
            Schema::table('fee_demands', function (Blueprint $table) {
                $table->dropForeign('fk_fee_demands_split');
                $table->dropColumn('fee_instalment_split_id');
            });
        }

        if (Schema::hasColumn('fee_demands', 'split_from_id')) {
            Schema::table('fee_demands', function (Blueprint $table) {
                $table->dropForeign('fk_fee_demands_split_from');
                $table->dropColumn('split_from_id');
            });
        }

        if (Schema::hasColumn('fee_demands', 'split_part')) {
            Schema::table('fee_demands', fn (Blueprint $table) => $table->dropColumn('split_part'));
        }

        Schema::dropIfExists('fee_instalment_splits');
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$name]))->isNotEmpty();
    }
};
