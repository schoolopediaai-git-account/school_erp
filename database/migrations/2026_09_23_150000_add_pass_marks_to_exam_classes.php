<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pass marks are a number, set with the marks distribution - "out of 100,
 * 33 to pass" - for each exam and class (owner, 2026-09-23), not a percentage
 * kept on the subject. A Periodic Test out of 10 and a Term exam out of 80 each
 * say what passes them.
 *
 * Every split already saved is given the pass marks its subjects' percentage
 * came to, so no result that has been made changes: the most common pass
 * percentage among the class's subjects in that exam, of the class's total,
 * rounded up. A class whose subjects set none keeps none.
 *
 * subjects.pass_percent and practical_pass_percent stay as columns - nothing
 * reads them any more.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exam_classes', 'pass_marks')) {
            Schema::table('exam_classes', function (Blueprint $table) {
                $table->unsignedSmallInteger('pass_marks')->nullable()->after('school_class_id');
            });
        }

        $totals = DB::table('exam_components')
            ->select('exam_id', 'school_class_id', DB::raw('sum(marks) as total'))
            ->groupBy('exam_id', 'school_class_id')
            ->get();

        foreach ($totals as $row) {
            $percents = DB::table('exam_subjects')
                ->join('subjects', 'subjects.id', '=', 'exam_subjects.subject_id')
                ->where('exam_subjects.exam_id', $row->exam_id)
                ->where('exam_subjects.school_class_id', $row->school_class_id)
                ->whereNotNull('subjects.pass_percent')
                ->pluck('subjects.pass_percent');

            if ($percents->isEmpty() || (int) $row->total <= 0) {
                continue;
            }

            $percent = (int) $percents->countBy()->sortDesc()->keys()->first();

            DB::table('exam_classes')
                ->where('exam_id', $row->exam_id)
                ->where('school_class_id', $row->school_class_id)
                ->whereNull('pass_marks')
                ->update(['pass_marks' => (int) ceil((int) $row->total * $percent / 100)]);
        }
    }

    public function down(): void
    {
        Schema::table('exam_classes', function (Blueprint $table) {
            $table->dropColumn('pass_marks');
        });
    }
};
