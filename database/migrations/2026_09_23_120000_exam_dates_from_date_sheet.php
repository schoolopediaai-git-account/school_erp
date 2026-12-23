<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An exam no longer asks for its own days (owner, 2026-09-23: the Add/Change
 * exam form is a name, the classes and a note). Its days are its date
 * sheet's: the first and the last day a paper is dated, kept by
 * ExamService::syncDates() whenever a paper changes. Until a paper is dated
 * an exam has no days, so the columns may be empty.
 *
 * Kind and term stay as columns, and as the school's lists - an exam already
 * set keeps them - but nothing asks for them now; a new exam is a term exam.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->date('starts_on')->nullable()->change();
            $table->date('ends_on')->nullable()->change();
        });

        // An exam with papers already dated takes its days from them.
        $spans = DB::table('exam_subjects')
            ->whereNotNull('exam_on')
            ->groupBy('exam_id')
            ->selectRaw('exam_id, min(exam_on) as first_day, max(exam_on) as last_day')
            ->get();

        foreach ($spans as $span) {
            DB::table('exams')->where('id', $span->exam_id)->update([
                'starts_on' => $span->first_day,
                'ends_on' => $span->last_day,
            ]);
        }
    }

    public function down(): void
    {
        // Not reversible without inventing days for an exam that has none.
    }
};
