<?php

namespace Database\Seeders;

use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Services\AcademicStructureService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Seeder;

/**
 * The two choices a CBSE school of this shape actually offers:
 *
 *   - VI to VIII pick a third language, Sanskrit or French;
 *   - IX and X pick a skill subject, Computer Science or Information
 *     Technology.
 *
 * Most students are given a pick so the screens open on a school that has
 * decided; one section is deliberately left undecided, because "who has not
 * chosen yet" is the question this module exists to answer.
 *
 * The alternative subject carries no timetable periods: an option group runs
 * in one slot, and the timetable counts that slot once, under the subject
 * the class already had. Parallel groups are not modelled yet.
 */
class OptionalSubjectSeeder extends Seeder
{
    /** Class codes => [group name, the subject already taught, its alternative]. */
    private const CHOICES = [
        'VI' => ['Third language', 'SANS', 'FR'],
        'VII' => ['Third language', 'SANS', 'FR'],
        'VIII' => ['Third language', 'SANS', 'FR'],
        'IX' => ['Skill subject', 'COMP', 'IT'],
        'X' => ['Skill subject', 'COMP', 'IT'],
    ];

    /** The section left to decide for itself, so the screen has work to show. */
    private const UNDECIDED = ['VIII' => 'C'];

    public function run(): void
    {
        $context = app(SchoolContext::class);

        if ($context->school() === null || $context->session() === null) {
            return;
        }

        $options = app(StudentSubjectService::class);
        $structure = app(AcademicStructureService::class);

        $alternatives = [
            'FR' => ['name' => 'French', 'short_name' => 'Fr', 'type' => 'THEORY', 'is_elective' => true, 'pass_percent' => 33],
            'IT' => ['name' => 'Information Technology', 'short_name' => 'IT', 'type' => 'BOTH', 'is_elective' => true, 'pass_percent' => 33],
        ];

        $subjects = Subject::query()->get()->keyBy('code');

        foreach ($alternatives as $code => $row) {
            if (! $subjects->has($code)) {
                $subjects[$code] = $structure->saveSubject($row + ['code' => $code, 'source' => 'BOARD', 'category' => 'SCHOLASTIC']);
            }
        }

        foreach (self::CHOICES as $classCode => [$group, $taught, $alternative]) {
            $class = SchoolClass::query()->where('code', $classCode)->first();

            if ($class === null || ! $subjects->has($taught) || ! $subjects->has($alternative)) {
                continue;
            }

            // The alternative joins the class without taking timetable periods.
            $structure->assignSubject($class, $subjects[$alternative]);

            foreach ([$taught, $alternative] as $code) {
                $options->setOptional($class, $subjects[$code], true, $group);
            }

            $this->choose($options, $class, $subjects[$taught], $subjects[$alternative]);
        }
    }

    private function choose(StudentSubjectService $options, SchoolClass $class, Subject $taught, Subject $alternative): void
    {
        $skip = self::UNDECIDED[$class->code] ?? null;

        foreach ($class->sections()->wherePivot('is_active', true)->get() as $section) {
            if ($section->name === $skip) {
                continue;
            }

            foreach ($options->roster($class, $section)->values() as $index => $row) {
                // Every third on the roll takes the newer subject - the way a
                // real option list splits.
                $subject = $index % 3 === 2 ? $alternative : $taught;
                $options->pick($row['student'], $subject);
            }
        }
    }
}
