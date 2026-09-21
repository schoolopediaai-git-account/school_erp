<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One pass mark per subject, as a percentage (owner's call, 2026-09-13).
 *
 * The marks distribution - what theory, practical and internal are each out
 * of - moved to exam setup (M11-02), set by the admin or principal per exam.
 * What stays with the subject is the one rule that holds across every exam:
 * the share of the marks it takes to pass. It is a percentage because the
 * maximum now belongs to the exam - a unit test out of 20 and the annual exam
 * out of 80 both pass at 33%, and an absolute "26" would mean nothing without
 * the "out of" that no longer lives here.
 *
 * Null is "no pass mark" - usual for a school's own subject that is examined
 * but never holds a child back - and is not the same as 0.
 *
 * **The old columns are not dropped.** `subjects.*_max / *_pass` and the
 * per-class override on `class_subject` keep their numbers so exam setup can
 * offer them as a starting point. This migration only reads them, to give
 * every existing subject the percentage its old scheme implied.
 */
return new class extends Migration
{
    /** Named here, not read from the model: a migration must not move when the model does. */
    private const PARTS = ['theory', 'practical', 'internal'];

    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->unsignedTinyInteger('pass_percent')->nullable()->after('category');
        });

        foreach (DB::table('subjects')->get() as $subject) {
            // A graded subject has no pass mark to carry over.
            if ($subject->category !== 'SCHOLASTIC') {
                continue;
            }

            $max = 0;
            $pass = 0;
            $setsOne = false;

            foreach (self::PARTS as $part) {
                $max += (int) $subject->{$part.'_max'};

                if ($subject->{$part.'_pass'} !== null) {
                    $pass += (int) $subject->{$part.'_pass'};
                    $setsOne = true;
                }
            }

            if ($setsOne && $max > 0) {
                DB::table('subjects')->where('id', $subject->id)->update([
                    'pass_percent' => max(1, min(100, (int) round($pass / $max * 100))),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropColumn('pass_percent');
        });
    }
};
