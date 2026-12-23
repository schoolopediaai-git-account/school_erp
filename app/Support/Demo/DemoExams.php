<?php

namespace App\Support\Demo;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamSubject;
use App\Models\GradeScale;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\ResultService;
use Illuminate\Support\Collection;
use Throwable;

/**
 * One exam for every class with a roll, marked and turned into a published
 * result - through the same services the Exams screens call, so every rule
 * (who sits what, what a box takes, how a result is made) applies exactly as
 * it would to a school (demo data only).
 *
 *   1. grade scales, only when the school has none: a marks scale for every
 *      class and a direct one for the graded subjects;
 *   2. the exam ("Half Yearly <year>") for every class with students and
 *      examinable subjects, each class given a marks distribution
 *      (MarkPatterns: written 100 up to Class V, written 80 + internal 20
 *      from Class VI) and every examinable subject put in;
 *   3. marks for every student on every list, made from the student: most
 *      between 55% and 95%, a weak few below the pass line, about one paper
 *      in fifty absent; each finished list submitted;
 *   4. a result setup of that exam at 100%, made and published.
 *
 * Every step checks what is there first: an exam, a distribution, a paper, a
 * mark or a result that already exists is left as it is.
 */
final class DemoExams
{
    public const EXAMS = 'exam_ids';

    public const SETUPS = 'result_setup_ids';

    public const SCALES = 'grade_scale_ids';

    /** Classes from this Roman number up get written + internal; below, one written paper. */
    private const SENIOR_FROM = 6;

    public function __construct(
        private readonly ExamService $exams,
        private readonly MarkDistributionService $distribution,
        private readonly MarkEntryService $entry,
        private readonly ResultService $results,
        private readonly GradeScaleService $grades,
    ) {}

    /** @return array<string, array{created: int, skipped: int, note: string}> */
    public function fill(AcademicSession $session, User $user, DemoManifest $manifest, callable $warn): array
    {
        $name = 'Half Yearly '.$session->starts_on->format('Y');
        $out = [
            'grade scales' => $this->gradeScales($manifest),
        ];

        $classes = $this->classesToExamine($session);

        if ($classes->isEmpty()) {
            return $out + ['exam' => ['created' => 0, 'skipped' => 0, 'note' => 'no class has students and exam subjects']];
        }

        $exam = Exam::query()->where('academic_session_id', $session->id)->where('name', $name)->first();
        $examCreated = 0;

        if ($exam === null) {
            $exam = $this->exams->saveExam([
                'name' => $name,
                'classes' => $classes->pluck('id')->all(),
                'note' => 'Whole of term 1 syllabus.',
            ], null, $user->id);
            $manifest->add(self::EXAMS, [$exam->id]);
            $examCreated = 1;
        }

        $sitting = $exam->classes()->pluck('school_classes.id')->map(fn ($id) => (int) $id)->all();
        $classes = $classes->filter(fn (SchoolClass $c) => in_array($c->id, $sitting, true))->values();

        $out['exam'] = ['created' => $examCreated, 'skipped' => 1 - $examCreated, 'note' => $name.', '.$classes->count().' classes'];
        $out['marks distribution'] = $this->distribute($exam, $classes, $warn);
        $out['exam subjects'] = $this->papers($exam, $classes, $warn);
        $out['marks'] = $this->marks($exam, $user, $warn);
        $out['results'] = $this->result($session, $exam, $name, $classes, $user, $manifest, $warn);

        return $out;
    }

    /** Take away the result setups and exams this command created, with their marks and results. */
    public function remove(DemoManifest $manifest): int
    {
        $removed = 0;

        // Gone for good, not removed-and-kept: they never were the school's.
        foreach (ResultSetup::query()->withTrashed()->whereKey($manifest->get(self::SETUPS))->get() as $setup) {
            $setup->forceDelete();
            $removed++;
        }

        // Marks, papers, distributions and lists go with the exam (ON DELETE CASCADE).
        foreach (Exam::query()->withTrashed()->whereKey($manifest->get(self::EXAMS))->get() as $exam) {
            $exam->forceDelete();
            $removed++;
        }

        $manifest->forget(self::SETUPS);
        $manifest->forget(self::EXAMS);

        return $removed;
    }

    /** @return array{created: int, skipped: int, note: string} */
    private function gradeScales(DemoManifest $manifest): array
    {
        if (GradeScale::query()->exists()) {
            return ['created' => 0, 'skipped' => GradeScale::query()->count(), 'note' => 'the school has its own'];
        }

        // Marks turned into a grade, for every class; and the grade a teacher
        // gives directly (art, GK), for every class too.
        $marks = $this->grades->createFromTemplate('percentage-five');
        $direct = $this->grades->createFromTemplate('cbse-coscholastic-3');
        $this->grades->setUses($direct, [], []);
        $manifest->add(self::SCALES, [$marks->id, $direct->id]);

        return ['created' => 2, 'skipped' => 0, 'note' => $marks->name.' + '.$direct->name];
    }

    /** @return Collection<int, SchoolClass> */
    private function classesToExamine(AcademicSession $session): Collection
    {
        $withRoll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->distinct()
            ->pluck('school_class_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return SchoolClass::query()->ordered()->get()
            ->filter(fn (SchoolClass $class) => in_array($class->id, $withRoll, true)
                && $this->exams->examinable($class)->isNotEmpty())
            ->values();
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @return array{created: int, skipped: int, note: string}
     */
    private function distribute(Exam $exam, Collection $classes, callable $warn): array
    {
        $set = $this->distribution->forExam($exam)->keys()->map(fn ($id) => (int) $id)->all();
        $todo = $classes->reject(fn (SchoolClass $c) => in_array($c->id, $set, true));
        $made = 0;

        foreach ($todo->groupBy(fn (SchoolClass $c) => $this->patternFor($c)) as $pattern => $group) {
            try {
                $rows = $this->distribution->patternRows($exam, (string) $pattern, $group->values());
                $total = array_sum(array_map(fn (array $row) => (int) $row['marks'], $rows));
                // 33% of the total to pass, the usual board line.
                $made += $this->distribution->save($exam, $group->pluck('id')->all(), $rows, (string) $pattern, (string) (int) ceil($total * 33 / 100));
            } catch (Throwable $e) {
                $warn("Marks distribution ({$pattern}): {$e->getMessage()}");
            }
        }

        return ['created' => $made, 'skipped' => count($set), 'note' => 'written 100 to V, written 80 + internal 20 from VI'];
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @return array{created: int, skipped: int, note: string}
     */
    private function papers(Exam $exam, Collection $classes, callable $warn): array
    {
        $made = 0;
        $had = 0;

        foreach ($classes as $class) {
            $have = ExamSubject::query()->where('exam_id', $exam->id)->where('school_class_id', $class->id)->pluck('subject_id')->map(fn ($id) => (int) $id)->all();

            foreach ($this->exams->examinable($class) as $subject) {
                if (in_array($subject->id, $have, true)) {
                    $had++;

                    continue;
                }

                try {
                    $this->exams->includePaper($exam, $class, $subject);
                    $made++;
                } catch (Throwable $e) {
                    $warn("{$subject->name} in {$class->name}: {$e->getMessage()}");
                }
            }
        }

        return ['created' => $made, 'skipped' => $had, 'note' => 'every examinable subject of each class'];
    }

    /** @return array{created: int, skipped: int, note: string} */
    private function marks(Exam $exam, User $user, callable $warn): array
    {
        $boxes = 0;
        $alreadyDone = 0;
        $lists = 0;
        $submitted = 0;

        foreach ($this->entry->sheets($exam, $user) as $list) {
            $lists++;

            try {
                $sheet = $this->entry->sheet($exam, $list['class'], $list['section'], $list['subject'], $user);
                $grades = $sheet['bands']->pluck('grade')->values();
                $rows = [];

                foreach ($sheet['rows'] as $row) {
                    if ($row['complete'] ?? false) {
                        $alreadyDone++;

                        continue;
                    }

                    $sid = (int) $row['student']->id;
                    $subjectId = (int) $list['subject']->id;
                    $absent = crc32("absent-{$exam->id}-{$sid}-{$subjectId}") % 50 === 0;

                    if ($sheet['graded']) {
                        if ($grades->isEmpty()) {
                            continue;
                        }

                        // A strong student gets the top grade; the scale's bands run best first.
                        $index = (int) min($grades->count() - 1, floor((1 - $this->strength($sid)) * $grades->count() * 1.4));
                        $rows[$sid] = [MarkEntryService::GRADE => $absent ? MarkEntryService::ABSENT : $grades[$index]];
                        $boxes++;

                        continue;
                    }

                    foreach ($sheet['entry'] as $part) {
                        $max = (int) $sheet['max'][$part->id];
                        $noise = ((crc32("mark-{$exam->id}-{$sid}-{$subjectId}-{$part->id}") % 25) - 12) / 100;
                        $share = max(0.08, min(1.0, $this->strength($sid) + $noise));
                        $rows[$sid][$part->id] = $absent ? 'A' : (string) (int) round($max * $share);
                        $boxes++;
                    }
                }

                if ($rows !== []) {
                    $saved = $this->entry->saveRows($exam, $list['class'], $list['section'], $list['subject'], $rows, $user);

                    foreach ($saved['errors'] as $studentId => $problems) {
                        $warn("Marks {$list['subject']->name} {$list['class']->name}, student {$studentId}: ".implode(' ', (array) $problems));
                    }
                }

                if (! in_array($list['status'], ['SUBMITTED'], true)) {
                    $this->entry->submit($exam, $list['class'], $list['section'], $list['subject'], $user);
                    $submitted++;
                }
            } catch (Throwable $e) {
                $warn("Marks {$list['subject']->name} {$list['class']->name}: {$e->getMessage()}");
            }
        }

        return ['created' => $boxes, 'skipped' => $alreadyDone, 'note' => "{$lists} subject lists, {$submitted} submitted now"];
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @return array{created: int, skipped: int, note: string}
     */
    private function result(AcademicSession $session, Exam $exam, string $name, Collection $classes, User $user, DemoManifest $manifest, callable $warn): array
    {
        $setup = ResultSetup::query()->where('academic_session_id', $session->id)->where('name', $name)->first();

        if ($setup?->isPublished()) {
            return ['created' => 0, 'skipped' => $setup->results()->count(), 'note' => 'already published'];
        }

        try {
            if ($setup === null) {
                $setup = $this->results->save([
                    'name' => $name,
                    'report_title' => $name.' Report Card',
                    'compartment_limit' => '1',
                    'classes' => $classes->pluck('id')->all(),
                    'exams' => [$exam->id => '100'],
                ]);
                $manifest->add(self::SETUPS, [$setup->id]);
            }

            $made = $this->results->generate($setup, $user);
            $this->results->publish($setup, $user);

            return ['created' => $made, 'skipped' => 0, 'note' => 'made and published'];
        } catch (Throwable $e) {
            $warn('Results: '.$e->getMessage());

            return ['created' => 0, 'skipped' => 0, 'note' => 'failed: '.$e->getMessage()];
        }
    }

    /**
     * How good a student is, 0.25-0.96, the same every run: about 8% weak
     * enough to fail a paper or two, the rest spread from average to top.
     */
    private function strength(int $studentId): float
    {
        $h = crc32('strength-'.$studentId);
        $band = $h % 100;
        $spread = (intdiv($h, 100) % 1000) / 1000;

        return match (true) {
            $band < 8 => 0.25 + $spread * 0.13,
            $band < 28 => 0.42 + $spread * 0.18,
            $band < 73 => 0.60 + $spread * 0.20,
            default => 0.80 + $spread * 0.16,
        };
    }

    /**
     * Written 100 up to Class V, written 80 + internal 20 from Class VI (by the
     * class's Roman code). Both total 100 on purpose: a subject's pass marks
     * on Settings -> Subjects are marks out of 100 (33), so a paper out of 50
     * would need 66% to pass.
     */
    private function patternFor(SchoolClass $class): string
    {
        return $this->roman((string) $class->code) >= self::SENIOR_FROM ? 'written-internal' : 'written-100';
    }

    /** I..XII as a number; 0 for a code that is not a Roman number (Nursery, LKG). */
    private function roman(string $code): int
    {
        $code = strtoupper(trim($code));

        if ($code === '' || ! preg_match('/^[IVX]+$/', $code)) {
            return 0;
        }

        $values = ['I' => 1, 'V' => 5, 'X' => 10];
        $total = 0;

        for ($i = 0, $n = strlen($code); $i < $n; $i++) {
            $value = $values[$code[$i]];
            $next = $i + 1 < $n ? $values[$code[$i + 1]] : 0;
            $total += $value < $next ? -$value : $value;
        }

        return $total;
    }
}
