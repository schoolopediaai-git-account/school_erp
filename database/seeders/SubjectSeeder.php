<?php

namespace Database\Seeders;

use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\AcademicStructureService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Seeder;

/**
 * A CBSE-shaped subject list, covering the cases that break a naive marks
 * scheme rather than ten copies of "100 marks, pass 33":
 *
 *   - a theory-only subject marked 80 + 20 internal, the Class X pattern
 *   - Science and Computer, examined as theory *and* practical
 *   - Physical education, practical only
 *   - Art and Work education, co-scholastic: graded, never marked
 *   - an elective nobody has to take
 */
class SubjectSeeder extends Seeder
{
    public function run(): void
    {
        $context = app(SchoolContext::class);
        $structure = app(AcademicStructureService::class);

        if ($context->school() === null || Subject::query()->exists()) {
            return;
        }

        $rows = [
            ['code' => 'ENG', 'name' => 'English', 'short_name' => 'Eng', 'type' => 'THEORY',
                'theory_max' => 80, 'theory_pass' => 26, 'internal_max' => 20, 'internal_pass' => 7],
            ['code' => 'HIN', 'name' => 'Hindi', 'short_name' => 'Hin', 'type' => 'THEORY',
                'theory_max' => 80, 'theory_pass' => 26, 'internal_max' => 20, 'internal_pass' => 7],
            ['code' => 'MATH', 'name' => 'Mathematics', 'short_name' => 'Math', 'type' => 'THEORY',
                'theory_max' => 80, 'theory_pass' => 26, 'internal_max' => 20, 'internal_pass' => 7],
            // Theory and practical: the case a single "max marks" column cannot
            // express at all.
            ['code' => 'SCI', 'name' => 'Science', 'short_name' => 'Sci', 'type' => 'BOTH',
                'theory_max' => 80, 'theory_pass' => 26, 'practical_max' => 20, 'practical_pass' => 7],
            ['code' => 'SST', 'name' => 'Social Science', 'short_name' => 'SSt', 'type' => 'THEORY',
                'theory_max' => 80, 'theory_pass' => 26, 'internal_max' => 20, 'internal_pass' => 7],
            ['code' => 'COMP', 'name' => 'Computer Science', 'short_name' => 'Comp', 'type' => 'BOTH',
                'theory_max' => 70, 'theory_pass' => 23, 'practical_max' => 30, 'practical_pass' => 10],
            ['code' => 'SANS', 'name' => 'Sanskrit', 'short_name' => 'Sans', 'type' => 'THEORY',
                'is_elective' => true, 'theory_max' => 80, 'theory_pass' => 26, 'internal_max' => 20, 'internal_pass' => 7],
            // Practical only.
            ['code' => 'PE', 'name' => 'Physical Education', 'short_name' => 'PE', 'type' => 'PRACTICAL',
                'practical_max' => 100, 'practical_pass' => 33],
            // Co-scholastic: graded, never marked.
            ['code' => 'ART', 'name' => 'Art Education', 'short_name' => 'Art', 'type' => 'PRACTICAL',
                'category' => 'CO_SCHOLASTIC'],
            ['code' => 'WORK', 'name' => 'Work Education', 'short_name' => 'Work', 'type' => 'PRACTICAL',
                'category' => 'CO_SCHOLASTIC'],
        ];

        foreach ($rows as $row) {
            $structure->saveSubject($row + [
                'category' => 'SCHOLASTIC',
                'is_elective' => false,
                'is_active' => true,
            ]);
        }

        // Put the core five on every class, so the screen opens with something
        // real to look at rather than an empty assignment list.
        $core = Subject::whereIn('code', ['ENG', 'HIN', 'MATH', 'SCI', 'SST'])->get();

        foreach (SchoolClass::query()->ordered()->get() as $class) {
            foreach ($core as $subject) {
                $structure->assignSubject($class, $subject);
            }
        }

        // Class X marks Science at 80 + 20 practical; the primary classes mark
        // it out of 100 with no practical at all. This is exactly the override
        // the class-subject row exists for.
        $science = Subject::where('code', 'SCI')->first();

        foreach (SchoolClass::query()->where('sequence', '<=', 50)->get() as $primary) {
            $structure->setClassSubjectScheme($primary, $science, [
                'theory_max' => 100,
                'theory_pass' => 33,
                'practical_max' => 0,
                'practical_pass' => 0,
            ]);
        }
    }
}
