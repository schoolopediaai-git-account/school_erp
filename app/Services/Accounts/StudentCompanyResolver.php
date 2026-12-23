<?php

namespace App\Services\Accounts;

use App\Models\Accounts\AccountCompany;
use App\Models\Enrollment;
use App\Models\Student;
use App\Services\FeeChartService;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;

/**
 * Which accounts company a student's money goes into (multi-company plan
 * §4.1) - the one place posters, Collect fees and fee reports ask.
 *
 * By the school's setting (schools.accounts_company_by):
 *   board      the student's board (students.board_id) -> account_company_boards (default)
 *   fee_chart  the fee chart the student follows this session -> account_company_fee_charts
 *   manual     students.account_company_id, picked on the student form
 *
 * Anything that leads to no company, or to one switched off, is the default
 * company - and is counted by unmappedCount() so Fees setup can warn.
 */
class StudentCompanyResolver
{
    public const BY_BOARD = 'board';

    public const BY_FEE_CHART = 'fee_chart';

    public const BY_MANUAL = 'manual';

    public function __construct(
        private readonly AccountsContext $companies,
        private readonly SchoolContext $schools,
        private readonly FeeChartService $feeCharts,
    ) {}

    /** The school's rule: board, fee_chart or manual. */
    public function mode(): string
    {
        $mode = (string) ($this->schools->school()->accounts_company_by ?? self::BY_BOARD);

        return in_array($mode, [self::BY_BOARD, self::BY_FEE_CHART, self::BY_MANUAL], true) ? $mode : self::BY_BOARD;
    }

    public function companyIdFor(Student|int $student): int
    {
        $id = $student instanceof Student ? (int) $student->id : $student;

        return $this->companyIdsFor([$id])[$id] ?? $this->companies->defaultCompanyId();
    }

    /**
     * @param  iterable<int>  $studentIds
     * @return array<int, int> student id => company id (every asked id present)
     */
    public function companyIdsFor(iterable $studentIds): array
    {
        $ids = [];
        foreach ($studentIds as $id) {
            $ids[(int) $id] = (int) $id;
        }

        $default = $this->companies->defaultCompanyId();
        $out = array_fill_keys(array_keys($ids), $default);

        if ($ids === []) {
            return $out;
        }

        foreach ($this->mappedIds(array_values($ids)) as $studentId => $companyId) {
            $out[$studentId] = $companyId;
        }

        return $out;
    }

    /** Students (not removed) whose board / chart / pick leads to no live company - they post to the default one. */
    public function unmappedCount(): int
    {
        // scope-exempt: removed students are left out by hand; the school is pinned in the where().
        $all = Student::query()->withoutGlobalScopes()
            ->where('school_id', $this->schools->schoolId())
            ->whereNull('deleted_at')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $mapped = 0;
        foreach (array_chunk($all, 1000) as $chunk) {
            $mapped += count($this->mappedIds($chunk));
        }

        return count($all) - $mapped;
    }

    /**
     * The students of $ids that lead to a live company, with it.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function mappedIds(array $ids): array
    {
        $mode = $this->mode();
        $live = $this->liveCompanyIds();
        $out = [];

        // scope-exempt: a student who has since left still has receipts to post; the school is pinned.
        $students = Student::query()->withoutGlobalScopes()
            ->where('school_id', $this->schools->schoolId())
            ->whereIn('id', $ids)
            ->get(['id', 'board_id', 'account_company_id']);

        if ($mode === self::BY_MANUAL) {
            foreach ($students as $s) {
                if ($s->account_company_id !== null && isset($live[(int) $s->account_company_id])) {
                    $out[(int) $s->id] = (int) $s->account_company_id;
                }
            }

            return $out;
        }

        $maps = $this->maps();

        if ($mode === self::BY_BOARD) {
            foreach ($students as $s) {
                $company = $s->board_id !== null ? ($maps['boards'][(int) $s->board_id] ?? null) : null;
                if ($company !== null) {
                    $out[(int) $s->id] = $company;
                }
            }

            return $out;
        }

        foreach ($this->chartIds($students->pluck('id')->map(fn ($id) => (int) $id)->all()) as $studentId => $chartId) {
            $company = $maps['charts'][$chartId] ?? null;
            if ($company !== null) {
                $out[$studentId] = $company;
            }
        }

        return $out;
    }

    /**
     * The fee chart each student follows (FeeChartService::studentChartId):
     * on their enrollment of the current session, else their latest one.
     *
     * @param  list<int>  $studentIds
     * @return array<int, int>
     */
    private function chartIds(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $sessionId = $this->schools->sessionId();

        // scope-exempt: every session's enrollment is read, the current one preferred; the school is pinned.
        $enrollments = Enrollment::query()->withoutGlobalScopes()
            ->where('school_id', $this->schools->schoolId())
            ->whereIn('student_id', $studentIds)
            ->orderByRaw('academic_session_id = ? DESC', [(int) $sessionId])
            ->orderByDesc('academic_session_id')
            ->get(['student_id', 'school_class_id', 'fee_chart_id'])
            ->unique('student_id');

        $classCharts = [];
        $out = [];

        foreach ($enrollments as $e) {
            if ($e->school_class_id === null) {
                continue;
            }

            $classId = (int) $e->school_class_id;
            $classCharts[$classId] ??= $this->feeCharts->classChartIds($classId);
            $out[(int) $e->student_id] = $this->feeCharts->studentChartId($classId, $e->fee_chart_id !== null ? (int) $e->fee_chart_id : null, $classCharts[$classId]);
        }

        return $out;
    }

    /**
     * Board / chart -> live company, read fresh on every call (two small
     * reads per batch): a mapping changed earlier in the same request must
     * count at once.
     *
     * @return array{boards: array<int, int>, charts: array<int, int>}
     */
    private function maps(): array
    {
        $schoolId = (int) $this->schools->schoolId();

        $live = $this->liveCompanyIds();
        $read = fn (string $table, string $column) => DB::table($table)
            ->where('school_id', $schoolId)
            ->pluck('company_id', $column)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => isset($live[$id]))
            ->all();

        return [
            'boards' => $read('account_company_boards', 'lookup_id'),
            'charts' => $read('account_company_fee_charts', 'fee_chart_id'),
        ];
    }

    /** @return array<int, true> */
    private function liveCompanyIds(): array
    {
        return AccountCompany::query()->active()->pluck('id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }
}
