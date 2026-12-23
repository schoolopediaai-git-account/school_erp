<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A notice for several classes (owner, 2026-12-03): a CLASS reader is a class,
 * with one section of it or (no section) all of it. Deleting a class or a
 * section for good takes the row with it: an emptied section would otherwise
 * turn "VI A" into the whole of VI.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notice_recipients', 'school_class_id')) {
            Schema::table('notice_recipients', function (Blueprint $table) {
                $table->foreignId('school_class_id')->nullable()->after('student_id')->constrained()->cascadeOnDelete();
            });
        }

        if (! Schema::hasColumn('notice_recipients', 'section_id')) {
            Schema::table('notice_recipients', function (Blueprint $table) {
                $table->foreignId('section_id')->nullable()->after('school_class_id')->constrained()->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('notice_recipients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('section_id');
            $table->dropConstrainedForeignId('school_class_id');
        });
    }
};
