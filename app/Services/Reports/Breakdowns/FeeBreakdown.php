<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\User;
use App\Services\IncompleteDataService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Reports -> Students · class-wise, "Fees": each student on the roll by how
 * much of their fees is paid - in full, in part, nothing yet, or nothing due.
 *
 * **The money is read exactly as Fee dues and Who pays what read it**
 * (FeeReportService::dues, FeeOverviewService::ledger), from the posted
 * ledger and never from a stored flag (ADR-009):
 *
 *   - the bill lines are this session's fee demands, cancelled ones left
 *     out - a Previous year pending fees line is one of them, so old dues
 *     count; a CARRIED or WRITTEN_OFF line owes nothing here, a SPLIT
 *     quarter keeps the payments made on it while its monthly lines owe the
 *     rest;
 *   - `balance` is the SUM of a line's entries, counted only while the line
 *     is OPEN and owes more than nothing (a credit on one line is not set
 *     against another) - so "Due till today"'s balance with every line is
 *     the student's row on Fee dues;
 *   - `paid` is the payments on those lines that still stand: a payment
 *     later reversed (a cancelled receipt) is left out, as
 *     FeeCalculationService::paidSoFar reads it;
 *   - `due` is paid + balance - what the student was asked for after every
 *     concession, waiver and RTE transfer, so Due - Paid = Balance on every
 *     row.
 *
 * A fine that has accrued but not been posted yet is not in these figures,
 * the same choice Fee dues makes (the nightly run posts it).
 *
 * The 'upto' filter: "Due till today" counts only the lines whose due date
 * has come (FeeOverviewService's `due`); "Whole session" counts every line.
 * An LWTC student has no ACTIVE enrolment, so is not on the roll at all.
 */
class FeeBreakdown implements Breakdown
{
    public const UPTO_TODAY = 'today';

    public const UPTO_SESSION = 'session';

    public const PAID = 'paid';

    public const PART = 'part';

    public const UNPAID = 'unpaid';

    public const NONE = 'none';

    /** Below this a rupee figure is zero - float dust from SUM. */
    private const ZERO = 0.004;

    public function __construct(private readonly IncompleteDataService $incomplete) {}

    public function key(): string
    {
        return 'fees';
    }

    public function label(): string
    {
        return __('Fees');
    }

    public function filters(): array
    {
        return [
            'upto' => [
                'label' => __('Fees due'),
                'type' => 'select',
                'options' => [
                    self::UPTO_TODAY => __('Due till today'),
                    self::UPTO_SESSION => __('Whole session'),
                ],
            ],
        ];
    }

    public function defaults(): array
    {
        return ['upto' => self::UPTO_TODAY];
    }

    public function values(array $filters): array
    {
        return [
            self::PAID => __('Paid in full'),
            self::PART => __('Paid part'),
            self::UNPAID => __('Nothing paid'),
            self::NONE => __('No fees due'),
        ];
    }

    public function mutedValues(): array
    {
        return [self::NONE];
    }

    public function counts(?User $for, array $filters, ?int $classId, ?int $sectionId, string $by): array
    {
        $group = $by === 'section' ? 'enrollments.section_id' : 'enrollments.school_class_id';
        $counts = [];

        $rows = $this->incomplete->roll($for, $classId, $sectionId)
            ->toBase()
            ->leftJoinSub($this->perStudent($filters), 'fee_split', 'fee_split.student_id', '=', 'students.id')
            ->selectRaw("{$group} as grp, ".self::valueSql().' as val, count(*) as students')
            ->groupByRaw('grp, val')
            ->get();

        foreach ($rows as $row) {
            $grp = (int) $row->grp;
            $counts[$grp][(string) $row->val] = ($counts[$grp][(string) $row->val] ?? 0) + (int) $row->students;
        }

        return $counts;
    }

    public function students(?User $for, array $filters, string $value, ?int $classId, ?int $sectionId): Builder
    {
        $query = $this->incomplete->roll($for, $classId, $sectionId)
            ->leftJoinSub($this->perStudent($filters), 'fee_split', 'fee_split.student_id', '=', 'students.id');

        if (array_key_exists($value, $this->values($filters))) {
            $query->whereRaw(self::valueSql().' = ?', [$value]);
        } else {
            $query->whereRaw('1 = 0');
        }

        return Breakdowns::inListOrder($query);
    }

    public function listColumns(array $filters, iterable $students): array
    {
        $ids = [];

        foreach ($students as $student) {
            $ids[] = (int) $student->id;
        }

        $sums = $ids === [] ? collect() : $this->perStudent($filters)
            ->whereIn('fee_demands.student_id', $ids)
            ->get()
            ->keyBy(fn (object $row) => (int) $row->student_id);

        $columns = [__('Due') => [], __('Paid') => [], __('Balance') => []];

        foreach ($ids as $id) {
            $row = $sums->get($id);
            $paid = Money::paise((float) ($row->paid ?? 0));
            $balance = Money::paise((float) ($row->balance ?? 0));

            $columns[__('Due')][$id] = Money::rupees(Money::paise($paid + $balance));
            $columns[__('Paid')][$id] = Money::rupees($paid);
            $columns[__('Balance')][$id] = Money::rupees($balance);
        }

        return $columns;
    }

    /**
     * One row per student with a bill line in reach: student_id, paid,
     * balance - two grouped queries' worth of SQL, joined in as a subquery.
     * Neither model has a session scope (BelongsToSession only stamps the id
     * on create), so both the bill lines and their ledger entries are pinned
     * here to the session picked in the top bar.
     *
     * @param  array<string, string|null>  $filters
     */
    private function perStudent(array $filters): QueryBuilder
    {
        // Per bill line, once: what it owes now, and the payments on it that
        // still stand (FeeOverviewService::ledger's reading).
        // A reversal keeps the session of the entry it negates
        // (FeeLedgerService::reverse), and an entry on a bill line carries that
        // line's session, so the session-filtered list is complete. Joined
        // rather than NOT EXISTS: a correlated subquery inside SUM() trips
        // ONLY_FULL_GROUP_BY once this is itself grouped.
        $sessionId = app(SchoolContext::class)->sessionId();

        $reversed = FeeLedgerEntry::query()
            ->where('academic_session_id', $sessionId)
            ->whereNotNull('reversal_of_id')
            ->select('reversal_of_id')
            ->distinct()
            ->toBase();

        $lines = FeeLedgerEntry::query()
            ->leftJoinSub($reversed, 'fee_reversed', 'fee_reversed.reversal_of_id', '=', 'fee_ledger_entries.id')
            ->where('fee_ledger_entries.academic_session_id', $sessionId)
            ->whereNotNull('fee_ledger_entries.fee_demand_id')
            ->selectRaw(
                'fee_ledger_entries.fee_demand_id, SUM(fee_ledger_entries.amount) AS balance, '
                .'-SUM(CASE WHEN fee_ledger_entries.type = ? AND fee_reversed.reversal_of_id IS NULL '
                .'THEN fee_ledger_entries.amount ELSE 0 END) AS paid',
                [FeeLedgerEntry::PAYMENT],
            )
            ->groupBy('fee_ledger_entries.fee_demand_id')
            ->toBase();

        $wholeSession = ($filters['upto'] ?? self::UPTO_TODAY) === self::UPTO_SESSION;

        return FeeDemand::query()
            ->joinSub($lines, 'fee_line', 'fee_line.fee_demand_id', '=', 'fee_demands.id')
            ->where('fee_demands.academic_session_id', $sessionId)
            ->where('fee_demands.status', '!=', FeeDemand::CANCELLED)
            ->when(! $wholeSession, fn (Builder $q) => $q->where('fee_demands.due_date', '<=', today()->toDateString()))
            ->selectRaw(
                'fee_demands.student_id, SUM(fee_line.paid) AS paid, '
                .'SUM(CASE WHEN fee_demands.status = ? AND fee_line.balance > ? THEN fee_line.balance ELSE 0 END) AS balance',
                [FeeDemand::OPEN, self::ZERO],
            )
            ->groupBy('fee_demands.student_id')
            ->toBase();
    }

    /** The value a roll row falls in, from the joined fee_split row (none when there is no row). */
    private static function valueSql(): string
    {
        $zero = self::ZERO;
        $balance = 'COALESCE(fee_split.balance, 0)';
        $paid = 'COALESCE(fee_split.paid, 0)';

        return "(CASE WHEN {$balance} > {$zero} AND {$paid} > {$zero} THEN '".self::PART."'"
            ." WHEN {$balance} > {$zero} THEN '".self::UNPAID."'"
            ." WHEN {$paid} > {$zero} THEN '".self::PAID."'"
            ." ELSE '".self::NONE."' END)";
    }
}
