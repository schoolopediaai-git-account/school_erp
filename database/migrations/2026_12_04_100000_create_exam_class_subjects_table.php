<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A class's exam subjects, set once a session and used by every exam the
 * class sits (owner, 2026-12-04). `exam_subjects` stays the paper of one exam;
 * `exam_classes.own_subjects` marks an exam set on its own.
 *
 * What is already set is kept: a class's list is taken from its exam with the
 * most subjects, and an exam whose subjects differ is marked as its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('exam_class_subjects')) {
            Schema::create('exam_class_subjects', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
                $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
                $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->nullable();
                $table->timestamps();

                $table->unique(['academic_session_id', 'school_class_id', 'subject_id'], 'uq_exam_class_subject');
            });
        }

        if (! Schema::hasColumn('exam_classes', 'own_subjects')) {
            Schema::table('exam_classes', function (Blueprint $table) {
                $table->boolean('own_subjects')->default(false)->after('school_class_id');
            });
        }

        $papers = DB::table('exam_subjects')
            ->join('exams', 'exams.id', '=', 'exam_subjects.exam_id')
            ->whereNull('exams.deleted_at')
            ->orderByRaw('exam_subjects.sort_order is null')
            ->orderBy('exam_subjects.sort_order')
            ->orderBy('exam_subjects.id')
            ->get(['exams.school_id', 'exams.academic_session_id', 'exam_subjects.exam_id', 'exam_subjects.school_class_id', 'exam_subjects.subject_id']);

        foreach ($papers->groupBy(fn ($p) => $p->academic_session_id.'-'.$p->school_class_id) as $rows) {
            $first = $rows->first();
            $where = ['academic_session_id' => $first->academic_session_id, 'school_class_id' => $first->school_class_id];

            // Already made by an earlier run that stopped half way.
            if (DB::table('exam_class_subjects')->where($where)->exists()) {
                continue;
            }

            $exams = $rows->groupBy('exam_id')->map(fn ($own) => $own->pluck('subject_id')->all());
            $list = $exams->sortByDesc(fn (array $ids) => count($ids))->first();

            DB::transaction(function () use ($exams, $list, $first, $where) {
                foreach ($exams as $examId => $ids) {
                    if ($ids !== $list) {
                        DB::table('exam_classes')
                            ->where(['exam_id' => $examId, 'school_class_id' => $first->school_class_id])
                            ->update(['own_subjects' => true]);
                    }
                }

                foreach ($list as $i => $subjectId) {
                    DB::table('exam_class_subjects')->insert($where + [
                        'school_id' => $first->school_id,
                        'subject_id' => $subjectId,
                        'sort_order' => $i + 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_class_subjects');

        if (Schema::hasColumn('exam_classes', 'own_subjects')) {
            Schema::table('exam_classes', fn (Blueprint $table) => $table->dropColumn('own_subjects'));
        }
    }
};
