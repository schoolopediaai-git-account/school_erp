<?php

namespace Database\Seeders;

use App\Models\Exam;
use App\Models\ExamSubject;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A session's exams, set up through ExamService and MarkDistributionService so
 * every rule applies to the demo exactly as it would to a school:
 *
 *   - **Periodic Test 1**, sat in July: Classes VI to X, one paper out of 40,
 *     date sheet out (its marks come from MarksSeeder);
 *   - **Half Yearly**, later this month: every class, every subject ticked for
 *     Exams, each paper dated, each class marked by the pattern for its stage -
 *     primary written and oral, VI–VIII with the periodic test brought in,
 *     IX–X with internal assessment of 20, XI–XII theory and practical - and
 *     its date sheet out, so Marks entry has its lists;
 *   - **Annual Exam**, in February, still a draft: every class has its marks
 *     distribution, no papers yet - the state Exam subjects starts from.
 *
 * Every step checks what is already there, so running it again only fills in
 * what is missing.
 */
class ExamSeeder extends Seeder
{
    /** What a periodic test covers. */
    private const PERIODIC = ['ENG', 'HIN', 'MATH', 'SCI', 'SST', 'SANS'];

    /** Which pattern marks which classes in the Half Yearly. */
    private const HALF_YEARLY = [
        'primary-oral' => ['NUR', 'LKG', 'UKG', 'I', 'II', 'III', 'IV', 'V'],
        'cbse-6-8-term' => ['VI', 'VII', 'VIII'],
        'cbse-9-10' => ['IX', 'X'],
        'cbse-11-12' => ['XI', 'XII'],
    ];

    /** And in the Annual Exam. */
    private const ANNUAL = [
        'primary-oral' => ['NUR', 'LKG', 'UKG', 'I', 'II', 'III', 'IV', 'V'],
        'written-internal' => ['VI', 'VII', 'VIII', 'IX', 'X'],
        'cbse-11-12' => ['XI', 'XII'],
    ];

    public function run(): void
    {
        $context = app(SchoolContext::class);
        $session = $context->session();

        if ($context->school() === null || $session === null) {
            return;
        }

        $exams = app(ExamService::class);
        $marks = app(MarkDistributionService::class);
        $author = User::query()->where('email', 'principal@school.test')->value('id')
            ?? User::query()->where('email', 'admin@school.test')->value('id');

        $all = SchoolClass::query()->ordered()->get();
        $middle = $all->whereIn('code', ['VI', 'VII', 'VIII', 'IX', 'X'])->values();

        if ($middle->isEmpty()) {
            return;
        }

        $start = CarbonImmutable::parse($session->starts_on);
        $named = fn (string $name) => Exam::query()->where('academic_session_id', $session->id)->where('name', $name)->first();

        // -------------------------------------------- Periodic Test 1, done
        if (! $named('Periodic Test 1')) {
            $from = $start->addMonths(3)->addDays(19);
            $pt = $exams->saveExam([
                'name' => 'Periodic Test 1',
                'kind' => 'PERIODIC_TEST',
                'term' => 1,
                'starts_on' => $from->toDateString(),
                'ends_on' => $from->addDays(11)->toDateString(),
                'classes' => $middle->pluck('id')->all(),
                'note' => 'Syllabus: chapters 1 to 4 in every subject.',
            ], null, $author);

            $this->distribute($marks, $pt, 'test-paper', $middle->pluck('id')->all());

            $days = $this->openDays($pt->starts_on, $pt->ends_on);

            foreach ($middle as $class) {
                $subjects = $exams->examinable($class)->filter(fn ($s) => in_array($s->code, self::PERIODIC, true))->values();

                foreach ($subjects as $i => $subject) {
                    if (isset($days[$i])) {
                        $this->paper($exams, $pt, $class, $subject, ['exam_on' => $days[$i]->toDateString(), 'starts_at' => '09:00', 'ends_at' => '10:30']);
                    }
                }
            }

            $this->publish($exams, $pt, $author);
        }

        // ---------------------------------------- Half Yearly, date sheet out
        $hy = $named('Half Yearly');

        if (! $hy) {
            $from = CarbonImmutable::today()->addDays(8)->max($start->addMonths(5));

            $hy = $exams->saveExam([
                'name' => 'Half Yearly',
                'kind' => 'TERM',
                'term' => 1,
                'starts_on' => $from->toDateString(),
                'ends_on' => $from->addDays(12)->min(CarbonImmutable::parse($session->ends_on))->toDateString(),
                'classes' => $all->pluck('id')->all(),
            ], null, $author);
        }

        if (! $hy->isPublished()) {
            $this->distributeStages($marks, $hy, self::HALF_YEARLY, $all);
            $this->allPapers($exams, $hy);
            $this->publish($exams, $hy, $author);
        }

        // ------------------------------------------ Annual Exam, still a draft
        if (! $named('Annual Exam')) {
            $from = $start->addMonths(10)->addDays(19);

            $annual = $exams->saveExam([
                'name' => 'Annual Exam',
                'kind' => 'TERM',
                'term' => 2,
                'starts_on' => $from->toDateString(),
                'ends_on' => $from->addDays(12)->min(CarbonImmutable::parse($session->ends_on))->toDateString(),
                'classes' => $all->pluck('id')->all(),
                'note' => 'Whole syllabus. Papers and dates to be set in January.',
            ], null, $author);

            $this->distributeStages($marks, $annual, self::ANNUAL, $all);
        }

        $this->command?->info('  Exams: '.Exam::query()->where('academic_session_id', $session->id)->count().' set up — '
            .Exam::query()->where('academic_session_id', $session->id)->where('status', Exam::PUBLISHED)->count().' with the date sheet out.');
    }

    /**
     * Every class's every examinable subject, dated. A class whose subjects
     * are all dated already is left as it is.
     *
     * Marked papers take a morning each; a class with more papers than days
     * goes on to afternoons. Subjects of one option group (Sanskrit or French)
     * share their slot, because each student sits only one. Graded subjects
     * share the last afternoon, 45 minutes each. A slot the rules refuse is
     * skipped for the next one.
     */
    private function allPapers(ExamService $exams, Exam $exam): void
    {
        $days = $this->openDays($exam->starts_on, $exam->ends_on);

        if ($days === []) {
            return;
        }

        $slots = [
            ...array_map(fn ($day) => [$day, '09:00', '12:00'], $days),
            ...array_map(fn ($day) => [$day, '13:00', '15:00'], $days),
        ];

        foreach ($exam->classes()->ordered()->get() as $class) {
            $subjects = $exams->examinable($class);

            if ($subjects->isEmpty()) {
                continue;
            }

            $dated = ExamSubject::query()
                ->where('exam_id', $exam->id)
                ->where('school_class_id', $class->id)
                ->whereNotNull('exam_on')
                ->pluck('subject_id');

            if ($subjects->pluck('id')->diff($dated)->isEmpty()) {
                continue;
            }

            $groups = DB::table('class_subject')->where('school_class_id', $class->id)->pluck('option_group', 'subject_id');

            $marked = $subjects->filter->entersMarks()
                ->groupBy(fn ($subject) => $groups->get($subject->id) ?: 'own-'.$subject->id)
                ->values();

            $next = 0;

            foreach ($marked as $group) {
                while ($next < count($slots)) {
                    [$day, $from, $to] = $slots[$next++];

                    try {
                        foreach ($group as $subject) {
                            $exams->savePaper($exam, $class, $subject, ['exam_on' => $day->toDateString(), 'starts_at' => $from, 'ends_at' => $to]);
                        }

                        break;
                    } catch (Throwable) {
                        continue;
                    }
                }
            }

            $last = end($days);

            foreach ($subjects->filter->isGraded()->values() as $i => $subject) {
                $this->paper($exams, $exam, $class, $subject, [
                    'exam_on' => $last->toDateString(),
                    'starts_at' => sprintf('%02d:00', 15 + $i),
                    'ends_at' => sprintf('%02d:45', 15 + $i),
                ]);
            }
        }
    }

    /** @param  array<string, list<string>>  $stages  pattern => class codes */
    private function distributeStages(MarkDistributionService $marks, Exam $exam, array $stages, $classes): void
    {
        $set = $marks->forExam($exam)->keys();

        foreach ($stages as $pattern => $codes) {
            $ids = $classes->whereIn('code', $codes)->pluck('id')->reject(fn ($id) => $set->contains($id))->values()->all();
            $this->distribute($marks, $exam, $pattern, $ids);
        }
    }

    /** @param  list<int>  $classIds */
    private function distribute(MarkDistributionService $marks, Exam $exam, string $pattern, array $classIds): void
    {
        if ($classIds === []) {
            return;
        }

        $classes = $exam->classes()->whereIn('school_classes.id', $classIds)->get();

        try {
            $rows = $marks->patternRows($exam, $pattern, $classes);
            // 33% of the total to pass, as a number - the usual board line.
            $total = array_sum(array_map(fn ($row) => (int) $row['marks'], $rows));
            $marks->save($exam, $classIds, $rows, $pattern, (string) (int) ceil($total * 33 / 100));
        } catch (Throwable $e) {
            $this->command?->warn("  {$exam->name}: {$pattern} not applied — {$e->getMessage()}");
        }
    }

    private function publish(ExamService $exams, Exam $exam, ?int $author): void
    {
        try {
            $exams->publish($exam, $author);
        } catch (Throwable $e) {
            $this->command?->warn("  {$exam->name} stays a draft — {$e->getMessage()}");
        }
    }

    /** Save a paper, or at least put the subject in - demo data, not a test. */
    private function paper(ExamService $exams, Exam $exam, SchoolClass $class, $subject, array $data): void
    {
        try {
            $exams->savePaper($exam, $class, $subject, $data);
        } catch (Throwable) {
            try {
                $exams->savePaper($exam, $class, $subject, ['exam_on' => $data['exam_on'] ?? null]);
            } catch (Throwable) {
                // Not examinable in this class after all.
            }
        }
    }

    /** @return list<CarbonImmutable> the days the school is open, in order */
    private function openDays(CarbonImmutable|\DateTimeInterface $from, CarbonImmutable|\DateTimeInterface $to): array
    {
        $attendance = app(AttendanceService::class);
        $days = [];

        for ($day = CarbonImmutable::parse($from); $day->lte($to); $day = $day->addDay()) {
            if ($attendance->closedReason($day) === null) {
                $days[] = $day;
            }
        }

        return $days;
    }
}
