<?php

namespace App\Services;

use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\RptExamResult;
use App\Support\Exams\ExamSubjectOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The exam read model (M12-08, PROJECT_PLAN 8.5): the one writer of
 * `rpt_exam_results`.
 *
 * Everything here is read from the stored results - never from marks - so
 * the figures agree with the tabulation and the report cards to the paisa.
 *
 * Two ways in, as 8.5 asks:
 *
 *   - **refresh(setup)** when a result is made: that result's rows are
 *     replaced whole, in one transaction, so a reader never sees half;
 *   - **rebuild()** nightly on the reports queue: every result again. It
 *     should change nothing; when it does, something wrote results without
 *     coming through here, and the numbers are right again by morning.
 */
class ExamReportService
{
    /** Rows written at a time. */
    private const CHUNK = 500;

    /** Replace one result's figures. Returns how many rows it now has. */
    public function refresh(ResultSetup $setup): int
    {
        // scope-exempt: the nightly rebuild runs with no school in context;
        // the setup id is the scope.
        $results = Result::query()
            ->withoutGlobalScopes()
            ->where('result_setup_id', $setup->id)
            ->get(['school_class_id', 'section_id', 'status', 'percent', 'grade', 'subjects']);

        $now = now();
        $rows = [];

        foreach ($results->groupBy('school_class_id') as $classId => $forClass) {
            // The whole class, then each section.
            $groups = [[null, $forClass]];

            foreach ($forClass->whereNotNull('section_id')->groupBy('section_id') as $sectionId => $forSection) {
                $groups[] = [(int) $sectionId, $forSection];
            }

            foreach ($groups as [$sectionId, $group]) {
                $base = [
                    'school_id' => $setup->school_id,
                    'academic_session_id' => $setup->academic_session_id,
                    'result_setup_id' => $setup->id,
                    'school_class_id' => (int) $classId,
                    'section_id' => $sectionId,
                    'refreshed_at' => $now,
                ];

                $rows[] = $base + $this->overall($group);

                foreach ($this->subjects($group) as $subjectId => $lines) {
                    $rows[] = $base + $this->subject((int) $subjectId, $lines);
                }
            }
        }

        DB::transaction(function () use ($setup, $rows) {
            // scope-exempt: as above, the setup id is the scope.
            RptExamResult::query()->withoutGlobalScopes()->where('result_setup_id', $setup->id)->delete();

            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                RptExamResult::query()->withoutGlobalScopes()->insert($chunk);
            }
        });

        return count($rows);
    }

    /**
     * Every result that has been made, again - the nightly safety net. A
     * result that has not been made has no figures.
     *
     * @return array{setups: int, rows: int}
     */
    public function rebuild(): array
    {
        $done = ['setups' => 0, 'rows' => 0];

        // scope-exempt: nightly, with no school in context; every school's.
        $setups = ResultSetup::query()->withoutGlobalScopes()->get();

        foreach ($setups as $setup) {
            if ($setup->generated_at === null) {
                RptExamResult::query()->withoutGlobalScopes()->where('result_setup_id', $setup->id)->delete();

                continue;
            }

            $done['rows'] += $this->refresh($setup);
            $done['setups']++;
        }

        return $done;
    }

    /**
     * What a screen shows for one class: its sections overall (the whole
     * class first), and its subjects for the class or one section.
     *
     * @return array{sections: Collection<int, RptExamResult>, subjects: Collection<int, RptExamResult>, refreshed_at: ?Carbon}
     */
    public function summary(ResultSetup $setup, int $classId, ?int $sectionId = null): array
    {
        $rows = RptExamResult::query()
            ->with(['section', 'subject'])
            ->where('result_setup_id', $setup->id)
            ->where('school_class_id', $classId)
            ->get();

        $sections = $rows->whereNull('subject_id')
            ->sortBy(fn (RptExamResult $r) => [$r->section_id === null ? 0 : 1, $r->section?->name])
            ->values();

        // In the class's Exam subjects list's order.
        $places = app(ExamSubjectOrder::class)->places($classId, (int) $setup->academic_session_id);

        $subjects = $rows->whereNotNull('subject_id')
            ->filter(fn (RptExamResult $r) => $r->section_id === $sectionId)
            ->sortBy(fn (RptExamResult $r) => $r->subject ? ExamSubjectOrder::key($places, null, $r->subject) : [2])
            ->values();

        return [
            'sections' => $sections,
            'subjects' => $subjects,
            'refreshed_at' => $rows->max('refreshed_at'),
        ];
    }

    // ============================================================ figures

    /**
     * @param  Collection<int, Result>  $results
     * @return array<string, mixed>
     */
    private function overall(Collection $results): array
    {
        $decided = $results->where('status', '!==', Result::INCOMPLETE);

        return [
            'subject_id' => null,
            'appeared' => $results->count(),
            'passed' => $results->where('status', Result::PASS)->count(),
            'compartment' => $results->where('status', Result::COMPARTMENT)->count(),
            'failed' => $results->where('status', Result::FAIL)->count(),
            'not_eligible' => $results->where('status', Result::NOT_ELIGIBLE)->count(),
            'incomplete' => $results->where('status', Result::INCOMPLETE)->count(),
            'absent' => 0,
        ] + $this->spread(
            $decided->pluck('percent')->filter(fn ($p) => $p !== null)->map(fn ($p) => (float) $p),
            $decided->map(fn (Result $r) => ['grade' => $r->grade, 'percent' => $r->percent]),
        );
    }

    /**
     * Every subject line in a group of results, by subject.
     *
     * @param  Collection<int, Result>  $results
     * @return Collection<int|string, Collection<int, array<string, mixed>>>
     */
    private function subjects(Collection $results): Collection
    {
        return $results->flatMap(fn (Result $r) => (array) $r->subjects)
            ->groupBy('id');
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function subject(int $subjectId, Collection $lines): array
    {
        $complete = $lines->where('complete', true);

        return [
            'subject_id' => $subjectId,
            'appeared' => $lines->count(),
            // Strictly: a subject with no pass mark has passed null, and
            // decides nobody either way.
            'passed' => $lines->where('passed', '===', true)->count(),
            'compartment' => 0,
            'failed' => $lines->where('passed', '===', false)->count(),
            'not_eligible' => 0,
            'incomplete' => $lines->where('complete', false)->count(),
            'absent' => $lines->where('absent', true)->count(),
        ] + $this->spread(
            $complete->where('graded', false)->pluck('percent')->filter(fn ($p) => $p !== null)->map(fn ($p) => (float) $p),
            $complete->map(fn ($l) => ['grade' => $l['grade'] ?? null, 'percent' => $l['percent'] ?? null]),
        );
    }

    /**
     * Average, highest, lowest, and how many got each grade - best grade
     * first, judged by the marks of those who got it; grades given without
     * marks, alphabetically.
     *
     * @param  Collection<int, float>  $percents
     * @param  Collection<int, array{grade: ?string, percent: mixed}>  $graded
     * @return array<string, mixed>
     */
    private function spread(Collection $percents, Collection $graded): array
    {
        $grades = $graded->filter(fn ($g) => ($g['grade'] ?? null) !== null && $g['grade'] !== '')
            ->groupBy('grade')
            ->sortBy(fn (Collection $rows, string $grade) => [
                -1 * (float) $rows->avg(fn ($g) => (float) ($g['percent'] ?? 0)),
                $grade,
            ])
            ->map(fn (Collection $rows) => $rows->count());

        return [
            'average_percent' => $percents->isEmpty() ? null : round($percents->avg(), 2),
            'highest_percent' => $percents->isEmpty() ? null : round($percents->max(), 2),
            'lowest_percent' => $percents->isEmpty() ? null : round($percents->min(), 2),
            'grades' => $grades->isEmpty() ? null : json_encode($grades->all()),
        ];
    }
}
