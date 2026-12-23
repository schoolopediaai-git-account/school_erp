<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Exam subjects takes a typed order number now - 1, 2, 3 (owner,
 * 2026-09-23) - where the arrows before it wrote 10, 20, 30. Each class's
 * papers are renumbered 1 upwards in the order they already print in, so
 * the numbers on screen are the ones a person would have typed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $groups = DB::table('exam_subjects')
            ->whereNotNull('sort_order')
            ->select('exam_id', 'school_class_id')
            ->distinct()
            ->get();

        foreach ($groups as $group) {
            $papers = DB::table('exam_subjects')
                ->where('exam_id', $group->exam_id)
                ->where('school_class_id', $group->school_class_id)
                ->whereNotNull('sort_order')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->pluck('id');

            foreach ($papers->values() as $i => $id) {
                DB::table('exam_subjects')->where('id', $id)->update(['sort_order' => $i + 1]);
            }
        }
    }

    public function down(): void
    {
        // The order stays as it prints; nothing to undo.
    }
};
