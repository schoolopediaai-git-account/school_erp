<?php

namespace App\Services;

use App\Models\FeeDemand;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who owes what, across the school (M08-12, M08-13).
 *
 * **Read from the posted ledger, in one query.** Asking
 * `FeeCalculationService::quote()` four hundred times would be correct and
 * unusable - it is built to answer about one student in front of a cashier.
 * This class answers about a school, so it aggregates in SQL and never loads a
 * demand it does not need.
 *
 * That has one consequence worth being plain about: **it shows fines that have
 * been posted, not fines that have merely accrued.** `fees:accrue` runs
 * nightly and posts them, and the collect screen re-posts before it takes any
 * money, so the two can differ only by a few hours on a line nobody has touched
 * today. The alternative - recomputing every fine on every page load - would
 * make the defaulter list unopenable in the week it matters most.
 *
 * Aging buckets are the thing the legacy system could not produce at all: its
 * defaulter screen gave one total per student and no sense of how old the money
 * was, which is the only question a principal actually asks.
 */
class FeeReportService
{
    /** Days overdue, bucketed the way a principal reads a list. */
    public const BUCKETS = [
        '0-30' => [0, 30],
        '31-60' => [31, 60],
        '61-90' => [61, 90],
        '90+' => [91, PHP_INT_MAX],
    ];

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * One row per student who owes something.
     *
     * @param  array{class?: ?int, section?: ?int, bucket?: ?string, search?: ?string, min?: ?float, company?: ?int}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function dues(array $filters = [], Carbon|string|null $on = null, ?int $sessionId = null): Collection
    {
        return $this->owing($filters, $on, $sessionId, lateOnly: false);
    }

    /**
     * The list behind dues() and defaulters(). With $lateOnly a row counts
     * only the bill lines already past their due date - the balance, the
     * line count and the "at least" filter all read the late money alone,
     * and a student with nothing late is left out (owner, 2026-11-26:
     * the defaulter list shows pending dues, never coming ones).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function owing(array $filters, Carbon|string|null $on, ?int $sessionId, bool $lateOnly): Collection
    {
        $on = Carbon::parse($on ?? now())->startOfDay();
        $sessionId ??= $this->context->sessionId();
        $lateBefore = app(FeeDefaulterRuleService::class)->lateBefore($on)->toDateString();

        // Balance per bill line, once, in the database.
        $balances = DB::table('fee_ledger_entries')
            ->select('fee_demand_id', DB::raw('SUM(amount) as balance'))
            ->whereNotNull('fee_demand_id')
            ->groupBy('fee_demand_id');

        $rows = DB::table('fee_demands as d')
            ->joinSub($balances, 'b', 'b.fee_demand_id', '=', 'd.id')
            ->join('students as s', 's.id', '=', 'd.student_id')
            ->leftJoin('enrollments as e', function ($join) use ($sessionId) {
                $join->on('e.student_id', '=', 'd.student_id')
                    ->where('e.academic_session_id', '=', $sessionId);
            })
            ->leftJoin('school_classes as c', 'c.id', '=', 'e.school_class_id')
            ->leftJoin('sections as sec', 'sec.id', '=', 'e.section_id')
            ->where('d.academic_session_id', $sessionId)
            ->where('d.status', FeeDemand::OPEN)
            ->where('b.balance', '>', 0)
            ->whereNull('s.deleted_at')
            ->when($filters['class'] ?? null, fn ($q, $class) => $q->where('e.school_class_id', $class))
            ->when($filters['section'] ?? null, fn ($q, $section) => $q->where('e.section_id', $section))
            ->when($filters['search'] ?? null, function ($q, $term) {
                $like = '%'.$term.'%';
                $q->where(fn ($w) => $w->where('s.first_name', 'like', $like)
                    ->orWhere('s.last_name', 'like', $like)
                    ->orWhere('s.admission_no', 'like', $like));
            })
            // The "School" filter (multi-company plan §4.4).
            ->when(app(FeeCompanyService::class)->validFilter($filters['company'] ?? null), fn ($q, $company) => app(FeeCompanyService::class)->constrainStudents($q, 'd.student_id', [$company]))
            ->groupBy('d.student_id', 's.first_name', 's.middle_name', 's.last_name', 's.admission_no', 's.is_rte', 's.concession_type_id', 'c.name', 'c.sequence', 'sec.name')
            ->select([
                'd.student_id',
                's.first_name', 's.middle_name', 's.last_name', 's.admission_no',
                // For the RTE badge beside the name (owner, 2026-10-15).
                's.is_rte', 's.concession_type_id',
                'c.name as class_name', 'c.sequence as class_sequence', 'sec.name as section_name',
                DB::raw('SUM(b.balance) as balance'),
                // `lines` is reserved in MariaDB; an unquoted alias is a syntax error.
                DB::raw('COUNT(*) as line_count'),
                DB::raw('MIN(d.due_date) as oldest_due'),
            ])
            // Late = defaulted by the school's setting (FeeDefaulterRuleService).
            ->selectRaw('SUM(CASE WHEN d.due_date < ? THEN b.balance ELSE 0 END) as late_balance', [$lateBefore])
            ->selectRaw('SUM(CASE WHEN d.due_date < ? THEN 1 ELSE 0 END) as late_count', [$lateBefore])
            ->orderBy('c.sequence')
            ->orderBy('s.first_name')
            ->get();

        // RTE means what Student::isRte() means: ticked, or RTE as the concession.
        $rteConcession = app(LookupCatalogue::class)->find('concession_type', 'RTE');

        return $rows
            ->map(function ($row) use ($on, $rteConcession, $lateOnly) {
                $oldest = Carbon::parse($row->oldest_due);
                $days = max(0, (int) $oldest->diffInDays($on, false));

                return [
                    'student_id' => (int) $row->student_id,
                    'name' => trim(implode(' ', array_filter([$row->first_name, $row->middle_name, $row->last_name]))),
                    'rte' => (bool) $row->is_rte || ($rteConcession !== null && (int) $row->concession_type_id === $rteConcession),
                    'admission_no' => $row->admission_no,
                    'class' => trim(($row->class_name ?? '—').($row->section_name ? ' ('.$row->section_name.')' : '')),
                    // For sorting by class in class order, not A to Z.
                    'class_sequence' => $row->class_sequence !== null ? (int) $row->class_sequence : null,
                    'lines' => $lateOnly ? (int) $row->late_count : (int) $row->line_count,
                    'oldest_due' => $oldest,
                    'days_overdue' => $days,
                    'bucket' => $this->bucketFor($days),
                    'balance' => Money::paise((float) ($lateOnly ? $row->late_balance : $row->balance)),
                ];
            })
            ->when($lateOnly, fn (Collection $rows) => $rows->filter(fn (array $row) => $row['days_overdue'] > 0 && $row['balance'] > 0.004)->values())
            ->when(
                ($filters['bucket'] ?? null) !== null && ($filters['bucket'] ?? '') !== '',
                fn (Collection $rows) => $rows->where('bucket', $filters['bucket'])->values(),
            )
            ->when(
                ($filters['min'] ?? null) > 0,
                fn (Collection $rows) => $rows->where('balance', '>=', (float) $filters['min'])->values(),
            )
            ->values();
    }

    /**
     * The same list, added up by how old the money is.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, array{count: int, total: float}>
     */
    public function aging(Collection $rows): array
    {
        $summary = [];

        foreach (array_keys(self::BUCKETS) as $bucket) {
            $inBucket = $rows->where('bucket', $bucket);

            $summary[$bucket] = [
                'count' => $inBucket->count(),
                'total' => Money::paise((float) $inBucket->sum('balance')),
            ];
        }

        return $summary;
    }

    /**
     * One student's bill lines, for the row that opens on the dues list.
     *
     * @return Collection<int, FeeDemand>
     */
    public function linesFor(int $studentId, ?int $sessionId = null, bool $lateOnly = false): Collection
    {
        return FeeDemand::query()
            ->where('student_id', $studentId)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->open()
            ->when($lateOnly, fn ($q) => $q->where('due_date', '<', app(FeeDefaulterRuleService::class)->lateBefore()->toDateString()))
            ->withSum('entries as balance', 'amount')
            ->with('head')
            ->orderBy('due_date')
            ->get()
            ->filter(fn (FeeDemand $demand) => (float) $demand->balance > 0.004)
            ->values();
    }

    /**
     * linesFor() for many students at once - the Excel export of the dues
     * list, which puts every student's outstanding instalments on their row.
     * A fixed number of queries, however long the list.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, Collection<int, FeeDemand>> keyed by student id
     */
    public function linesForStudents(array $studentIds, ?int $sessionId = null, bool $lateOnly = false): Collection
    {
        $sessionId ??= $this->context->sessionId();

        return collect(array_chunk(array_values(array_unique($studentIds)), 500))
            ->flatMap(fn (array $ids) => FeeDemand::query()
                ->whereIn('student_id', $ids)
                ->where('academic_session_id', $sessionId)
                ->open()
                ->when($lateOnly, fn ($q) => $q->where('due_date', '<', app(FeeDefaulterRuleService::class)->lateBefore()->toDateString()))
                ->withSum('entries as balance', 'amount')
                ->with('head')
                ->orderBy('due_date')
                ->orderBy('id')
                ->get())
            ->filter(fn (FeeDemand $demand) => (float) $demand->balance > 0.004)
            ->groupBy(fn (FeeDemand $demand) => (int) $demand->student_id);
    }

    /** What the school is owed in total, and by how many students. */
    public function totals(Collection $rows): array
    {
        return [
            'students' => $rows->count(),
            'total' => Money::paise((float) $rows->sum('balance')),
            'overdue' => Money::paise((float) $rows->where('days_overdue', '>', 0)->sum('balance')),
        ];
    }

    /**
     * Students to chase - only those genuinely past the due date, and only
     * the money that is late: an instalment still to come is not counted.
     */
    public function defaulters(array $filters = [], Carbon|string|null $on = null, ?int $sessionId = null): Collection
    {
        return $this->owing($filters, $on, $sessionId, lateOnly: true);
    }

    /**
     * The latest receipts issued in the session picked in the top bar
     * (receipts carry no session scope, so it is filtered here), newest first - the
     * dashboard's "Latest fee receipts". A cancelled receipt is not money in,
     * so it is left out. Student, their class this session and the payment
     * mode come eager-loaded: a fixed number of queries, whatever the limit.
     *
     * @return Collection<int, FeeReceipt>
     */
    public function latestReceipts(int $limit = 5): Collection
    {
        return FeeReceipt::query()
            ->issued()
            ->where('academic_session_id', $this->context->sessionId())
            ->with(['mode', 'student.currentEnrollment.schoolClass', 'student.currentEnrollment.section'])
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    private function bucketFor(int $days): string
    {
        foreach (self::BUCKETS as $name => [$from, $to]) {
            if ($days >= $from && $days <= $to) {
                return $name;
            }
        }

        return array_key_first(self::BUCKETS);
    }
}
