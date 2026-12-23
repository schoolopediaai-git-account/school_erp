<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A subject's pass marks, as numbers, on the Subjects page (owner,
 * 2026-09-23): theory pass marks for a subject examined in theory, practical
 * pass marks for one examined in practical, both for one examined in both -
 * and then each part has to be passed on its own.
 *
 * They are the subject's default. An exam can still say otherwise: a number
 * typed beside the subject on Exam subjects, or the class's pass marks on
 * Marks distribution (ExamSubject::passMarksFor).
 *
 * The old percentages (pass_percent, practical_pass_percent) are not turned
 * into these: a percentage has no total to be a number of.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            if (! Schema::hasColumn('subjects', 'theory_pass_marks')) {
                $table->unsignedSmallInteger('theory_pass_marks')->nullable()->after('practical_pass_percent');
            }
            if (! Schema::hasColumn('subjects', 'practical_pass_marks')) {
                $table->unsignedSmallInteger('practical_pass_marks')->nullable()->after('theory_pass_marks');
            }
        });
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropColumn(['theory_pass_marks', 'practical_pass_marks']);
        });
    }
};
