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
            ['code' => 'ENG', 'name' => 'English', 'short_name' => 'Eng', 'type' => 'THEORY'],
            ['code' => 'HIN', 'name' => 'Hindi', 'short_name' => 'Hin', 'type' => 'THEORY'],
            ['code' => 'MATH', 'name' => 'Mathematics', 'short_name' => 'Math', 'type' => 'THEORY'],
            // Theory and practical.
            ['code' => 'SCI', 'name' => 'Science', 'short_name' => 'Sci', 'type' => 'BOTH'],
            ['code' => 'SST', 'name' => 'Social Science', 'short_name' => 'SSt', 'type' => 'THEORY'],
            ['code' => 'COMP', 'name' => 'Computer Science', 'short_name' => 'Comp', 'type' => 'BOTH'],
            ['code' => 'SANS', 'name' => 'Sanskrit', 'short_name' => 'Sans', 'type' => 'THEORY',
                'is_elective' => true],
            // Practical only.
            ['code' => 'PE', 'name' => 'Physical Education', 'short_name' => 'PE', 'type' => 'PRACTICAL',
                // Marked, and shown as a grade on the report card.
                'result_as' => 'MARKS_TO_GRADE'],
            // Co-scholastic: graded, never marked.
            ['code' => 'ART', 'name' => 'Art Education', 'short_name' => 'Art', 'type' => 'PRACTICAL',
                'category' => 'CO_SCHOLASTIC'],
            ['code' => 'WORK', 'name' => 'Work Education', 'short_name' => 'Work', 'type' => 'PRACTICAL',
                'category' => 'CO_SCHOLASTIC'],
            // The school's own: no board prescribes these. Moral Science is
            // examined but sets no pass mark - nobody is held back over it -
            // and GK is graded. Neither goes on the transfer certificate.
            ['code' => 'MORAL', 'name' => 'Moral Science', 'short_name' => 'Moral', 'type' => 'THEORY', 'pass_percent' => null,
                'source' => 'SCHOOL'],
            ['code' => 'GK', 'name' => 'General Knowledge', 'short_name' => 'GK', 'type' => 'THEORY',
                'source' => 'SCHOOL', 'category' => 'CO_SCHOLASTIC'],
        ];

        foreach ($rows as $row) {
            $structure->saveSubject($row + [
                'source' => 'BOARD',
                'category' => 'SCHOLASTIC',
                // CBSE's pass mark. A graded subject has none whatever this says.
                'pass_percent' => 33,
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
    }
}
