<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The order an exam's papers print in on the marksheet, class by class - set
 * on Exam subjects. Classes XI and XII need it most: English, then the stream
 * subjects, then the elective, whatever order the Subjects list keeps.
 *
 * Empty means "not placed yet": the paper follows the placed ones in the
 * subject's own order, so nothing already set up moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exam_subjects', 'sort_order')) {
            Schema::table('exam_subjects', function (Blueprint $table) {
                $table->unsignedSmallInteger('sort_order')->nullable()->after('subject_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('exam_subjects', function (Blueprint $table) {
            $table->dropColumn('sort_order');
        });
    }
};
