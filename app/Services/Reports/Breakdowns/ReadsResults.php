<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\GradeScale;
use App\Models\ResultSetup;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * What ResultBreakdown and SubjectMarksBreakdown share: the "Exam" filter.
 *
 * The thing a school produces a result for is a result setup ("Term 1",
 * "Annual") - its students' results are stored whole in `results` when it is
 * made (ResultService::generate), every subject's marks and grade included.
 * So both kinds read those stored rows and never work a mark out again: a
 * count here always agrees with the tabulation sheet and the report card.
 * A setup not made yet has no rows - everybody is "No result yet".
 */
trait ReadsResults
{
    /** @var array<int, ResultSetup|null> */
    private array $setups = [];

    /**
     * This session's result setups, newest first; one not made yet says so.
     *
     * @return array<string, string>
     */
    protected function examOptions(): array
    {
        return ResultSetup::query()
            ->where('academic_session_id', $this->resultSessionId())
            ->withCount('results')
            ->orderByDesc('id')
            ->get()
            ->mapWithKeys(fn (ResultSetup $s) => [
                (string) $s->id => $s->results_count > 0 ? $s->name : __(':name (not made yet)', ['name' => $s->name]),
            ])
            ->all();
    }

    /** The newest result setup that has been made, or null. */
    protected function defaultExam(): ?string
    {
        $id = ResultSetup::query()
            ->where('academic_session_id', $this->resultSessionId())
            ->has('results')
            ->orderByDesc('id')
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    /** @param  array<string, string|null>  $filters */
    protected function setup(array $filters): ?ResultSetup
    {
        $id = (int) ($filters['exam'] ?? 0);

        if ($id <= 0) {
            return null;
        }

        // ResultSetup has a school scope but no session scope (BelongsToSession
        // only stamps the id on create): a setup of another session is not
        // this report's, even when its id is typed into the URL.
        return $this->setups[$id] ??= ResultSetup::query()
            ->where('academic_session_id', $this->resultSessionId())
            ->find($id);
    }

    /** The session picked in the top bar - every exam choice comes from it. */
    protected function resultSessionId(): ?int
    {
        return app(SchoolContext::class)->sessionId();
    }

    /**
     * The grades of these scales in order - each scale's version in force
     * today, best grade first - from the grade scale tables, never typed.
     *
     * @param  iterable<GradeScale>  $scales
     * @return array<string, string> grade => label
     */
    protected function gradesOf(iterable $scales): array
    {
        $grades = [];

        foreach ($scales as $scale) {
            foreach ($scale->currentVersion()?->bands ?? [] as $band) {
                $grades[(string) $band->grade] ??= (string) $band->grade;
            }
        }

        return $grades;
    }

    /**
     * The students of a roll query in the page's list order.
     *
     * @param  Builder<Student>  $query
     * @return Builder<Student>
     */
    protected function ordered(Builder $query): Builder
    {
        return Breakdowns::inListOrder($query);
    }

    /** 84.00 -> "84", 47.50 -> "47.5"; null -> a dash. */
    protected static function number(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /** Joins this setup's stored result onto a roll query, one row or none per student. */
    protected static function joinResult(Builder $query, int $setupId): Builder
    {
        return $query->leftJoin('results', function ($join) use ($setupId) {
            $join->on('results.student_id', '=', 'students.id')
                ->where('results.result_setup_id', '=', $setupId);
        });
    }
}
