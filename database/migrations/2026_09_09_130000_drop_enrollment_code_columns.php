<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drop the class_code / section strings from enrollments.
 *
 * The class and section masters are the source of truth now. Keeping the
 * strings alongside the foreign keys would be two answers to the same
 * question, and the day they disagree is the day a report quietly splits one
 * class into two.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Backfill anything the seeder or an earlier save left behind, so no
        // enrolment loses its class on the way through.
        DB::statement('
            UPDATE enrollments e
            JOIN school_classes c ON c.school_id = e.school_id AND c.code = e.class_code
            SET e.school_class_id = c.id
            WHERE e.school_class_id IS NULL AND e.class_code IS NOT NULL
        ');

        DB::statement('
            UPDATE enrollments e
            JOIN sections s ON s.school_id = e.school_id AND s.name = e.section
            SET e.section_id = s.id
            WHERE e.section_id IS NULL AND e.section IS NOT NULL
        ');

        /*
         | Order matters on MySQL: school_id's foreign key leans on the old
         | index as its leftmost prefix, so dropping it first fails with
         | "needed in a foreign key constraint". Create the replacement, let
         | the constraint move onto it, then drop the old one.
         */
        Schema::table('enrollments', function (Blueprint $table) {
            $table->index(
                ['school_id', 'academic_session_id', 'school_class_id', 'section_id'],
                'idx_enrollments_class_section',
            );
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropIndex('idx_enrollments_class');
            $table->dropColumn(['class_code', 'section']);
        });
    }

    public function down(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            $table->string('class_code', 10)->nullable()->after('student_id');
            $table->string('section', 10)->nullable()->after('class_code');
            $table->index(
                ['school_id', 'academic_session_id', 'class_code', 'section'],
                'idx_enrollments_class',
            );
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropIndex('idx_enrollments_class_section');
        });
    }
};
