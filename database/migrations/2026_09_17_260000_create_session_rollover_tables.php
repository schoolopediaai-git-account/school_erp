<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Session rollover (M07-02 … M07-04, M07-09).
 *
 * The riskiest day of the school year: every student moves class at once. So
 * nothing moves until somebody has read the list.
 *
 *   - `session_rollovers`          one move from a session to the next: the
 *                                  result it reads, the rules it follows, and
 *                                  where it has got to (previewed, approved,
 *                                  done).
 *   - `session_rollover_students`  the list itself, a student a row: where
 *                                  they were, where they go, and why. A row
 *                                  changed by hand says so, and a second
 *                                  preview leaves it alone.
 *   - `academic_sessions.closed_at`  who closed the year, and when. What
 *                                  decides it is the flag that was already
 *                                  there, `is_locked` - until now nothing
 *                                  read it. A closed year's exam data is
 *                                  read-only until somebody with
 *                                  `session.reopen` opens it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_rollovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_session_id')->constrained('academic_sessions')->cascadeOnDelete();
            $table->foreignId('to_session_id')->constrained('academic_sessions')->cascadeOnDelete();
            // The result that decides who goes up. Null: everybody goes up.
            $table->foreignId('result_setup_id')->nullable()->constrained()->nullOnDelete();
            // What to do with a compartment, and with a student who has no
            // result: the school's decision, kept as data.
            $table->json('rules');
            // DRAFT, APPROVED, DONE
            $table->string('status', 10)->default('DRAFT');
            $table->timestamp('previewed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('executed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->unique(['from_session_id', 'to_session_id'], 'uq_session_rollover');
        });

        Schema::create('session_rollover_students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('session_rollover_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_class_id')->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('from_section_id')->nullable()->constrained('sections')->nullOnDelete();
            $table->foreignId('to_class_id')->nullable()->constrained('school_classes')->nullOnDelete();
            $table->foreignId('to_section_id')->nullable()->constrained('sections')->nullOnDelete();
            // PROMOTE, DETAIN, PASSED_OUT, SKIP
            $table->string('decision', 12);
            // Why, in words: "Passed", "Not passed", "No result".
            $table->string('reason', 120)->nullable();
            $table->string('result_status', 14)->nullable();
            $table->decimal('percent', 5, 2)->nullable();
            // Somebody decided this row by hand; a new preview keeps it.
            $table->boolean('overridden')->default(false);
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->unique(['session_rollover_id', 'student_id'], 'uq_rollover_student');
            $table->index(['session_rollover_id', 'decision'], 'idx_rollover_decision');
        });

        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('is_current');
            $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
        });

        // Rolling the year over, and closing it, is the admin's and the
        // principal's. A role the school has edited is given them once.
        foreach (['sessions.rollover', 'session.reopen'] as $ability) {
            foreach (DB::table('roles')->whereIn('code', ['admin', 'principal'])->whereNotNull('abilities_configured_at')->pluck('id') as $roleId) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', ['sessions.rollover', 'session.reopen'])->delete();

        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn('closed_at');
        });

        Schema::dropIfExists('session_rollover_students');
        Schema::dropIfExists('session_rollovers');
    }
};
