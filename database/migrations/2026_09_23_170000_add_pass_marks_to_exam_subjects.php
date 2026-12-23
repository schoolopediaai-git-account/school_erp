<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A subject's own pass marks in an exam - English 33, Maths 40 - typed beside
 * it on Exam subjects (owner, 2026-09-23). Empty: the class's pass marks from
 * its marks distribution.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exam_subjects', 'pass_marks')) {
            Schema::table('exam_subjects', function (Blueprint $table) {
                $table->unsignedSmallInteger('pass_marks')->nullable()->after('sort_order');
            });
        }
    }

    public function down(): void
    {
        Schema::table('exam_subjects', function (Blueprint $table) {
            $table->dropColumn('pass_marks');
        });
    }
};
