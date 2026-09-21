<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marks distribution (M11-02): what one class's result in one exam is made of.
 *
 * Three fixed boxes - theory, practical, internal - could not say what a CBSE
 * Class VII term result is: periodic test 10 + notebook 5 + subject enrichment
 * 5 + the term paper 80. So a result is now a list of named parts:
 *
 *   - `exam_components`      one part: exam x class, its title, what it is out
 *                            of, and where its marks come from -
 *                              WRITTEN    the paper sat in this exam
 *                              PRACTICAL  sat as a practical
 *                              INTERNAL   assessed in class through the term
 *                              CARRIED    brought in from other exams
 *                                         (`carried_from`), the best
 *                                         `best_of` averaged and scaled
 *   - `exam_subjects.marks`  a subject's own numbers where it differs from its
 *                            class - {component id: marks}. Physics 70 + 30
 *                            in a class that is 80 + 20. 0 is "this part is
 *                            not in this subject's paper".
 *
 * **No board rule is stored as code.** Patterns a school can start from are a
 * data file (database/data/mark-patterns.php), each to be checked against the
 * current circular (ADR-019, R-21); what lands in these tables is what the
 * school saved.
 *
 * The theory / practical / internal maxima set so far are converted, not lost:
 * each exam x class gets a part for every box any of its papers used, at the
 * number most of its papers had, and a paper that differed keeps its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence')->default(1);
            $table->string('title', 60);
            $table->string('source', 12)->default('WRITTEN');
            $table->unsignedSmallInteger('marks');
            // CARRIED only: the exam ids its marks come from.
            $table->json('carried_from')->nullable();
            // CARRIED only: average the best N of them; null averages all.
            $table->unsignedTinyInteger('best_of')->nullable();
            // The pattern it was started from, for "from CBSE VI–VIII".
            $table->string('pattern', 40)->nullable();
            $table->timestamps();

            $table->index(['exam_id', 'school_class_id', 'sequence'], 'idx_exam_components_class');
        });

        Schema::table('exam_subjects', function (Blueprint $table) {
            $table->json('marks')->nullable()->after('subject_id');
        });

        $this->convert();

        Schema::table('exam_subjects', function (Blueprint $table) {
            $table->dropColumn(['theory_max', 'practical_max', 'internal_max']);
        });
    }

    public function down(): void
    {
        Schema::table('exam_subjects', function (Blueprint $table) {
            $table->unsignedSmallInteger('theory_max')->nullable()->after('subject_id');
            $table->unsignedSmallInteger('practical_max')->nullable()->after('theory_max');
            $table->unsignedSmallInteger('internal_max')->nullable()->after('practical_max');
            $table->dropColumn('marks');
        });

        // Distributions do not fold back into three boxes; they are dropped.
        Schema::dropIfExists('exam_components');
    }

    private function convert(): void
    {
        $boxes = [
            'theory_max' => ['Theory', 'WRITTEN'],
            'practical_max' => ['Practical', 'PRACTICAL'],
            'internal_max' => ['Internal assessment', 'INTERNAL'],
        ];

        $groups = DB::table('exam_subjects')->get()
            ->groupBy(fn ($paper) => $paper->exam_id.'-'.$paper->school_class_id);

        foreach ($groups as $papers) {
            $first = $papers->first();
            $parts = [];
            $sequence = 0;

            foreach ($boxes as $column => [$title, $source]) {
                $used = $papers->pluck($column)->filter(fn ($value) => (int) $value > 0);

                if ($used->isEmpty()) {
                    continue;
                }

                $common = (int) $used->countBy()->sortDesc()->keys()->first();

                $parts[$column] = [DB::table('exam_components')->insertGetId([
                    'school_id' => $first->school_id,
                    'exam_id' => $first->exam_id,
                    'school_class_id' => $first->school_class_id,
                    'sequence' => ++$sequence,
                    'title' => $title,
                    'source' => $source,
                    'marks' => $common,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]), $common];
            }

            foreach ($papers as $paper) {
                // A paper with no marks at all (a graded subject) keeps none.
                if (! (int) $paper->theory_max && ! (int) $paper->practical_max && ! (int) $paper->internal_max) {
                    continue;
                }

                $own = [];

                foreach ($parts as $column => [$id, $common]) {
                    if ((int) $paper->{$column} !== $common) {
                        $own[$id] = (int) $paper->{$column};
                    }
                }

                if ($own !== []) {
                    DB::table('exam_subjects')->where('id', $paper->id)->update(['marks' => json_encode($own)]);
                }
            }
        }
    }
};
