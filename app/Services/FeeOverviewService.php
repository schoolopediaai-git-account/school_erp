<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupHead;
use App\Models\FeeLedgerEntry;
use App\Models\Student;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Who pays what" (owner, 2026-09-26): every student on the roll, the fee
 * heads they carry and where each came from, and what the year comes to.
 *
 * Read-only. A head is listed from the bill lines it actually raised on the
 * student - not from the price typed on the group or the head - so a mid-year
 * joiner reads what they were billed, which is what the collect screen will
 * ask them for. Three sources, all ordinary assignments underneath:
 *
 *   - a fee group (`fee_group_id` set) - "via" is the group's name
 *   - a head given on its own (origin HEAD, no group) - "Given on its own"
 *   - a class price list or add-on from setup (origin SETUP) - its name
 *
 * **Money is read from the posted ledger**, the same reading as the dues
 * report (FeeReportService::dues): a bill line's balance is the SUM of its
 * entries, counted only while the line is OPEN and only when positive. So a
 * student's `balance` here is exactly their row on Fee dues - one-off lines
 * (previous-year dues, transport, library fines) included. Fee dues itself
 * lists more people on purpose: anybody who still owes, a student who left
 * (LWTC, TC) too; this screen and the dashboard read the roll. `due` is the
 * same sum over the lines whose due date has come; `paid` is payments not
 * reversed, as FeeCalculationService::paidSoFar reads them. A fine that has
 * accrued but not yet been posted (the nightly run posts it, and the counter
 * re-posts before taking money) is not in these figures - the dues report
 * says the same thing and makes the same choice, for the same reason: this
 * screen answers about a school, not about the one child at the counter.
 *
 * **A fixed number of queries whatever the roll's size** - the roll, the
 * assignments with their structures and groups, the bill lines with their
 * heads, one ledger aggregate, one look at earlier enrolments. Nothing is
 * asked per student.
 */
class FeeOverviewService
{
    /** "via" for a head somebody gave a student by hand, outside any group. */
    public const GIVEN_ON_ITS_OWN = 'Given on its own';

    /**
     * One row per student on the roll this session, in class order, then
     * section, roll number and name.
     *
     * `$show`: 'all', 'none' (no active fee assignment at all) or 'some' (at
     * least one). `$groupId` keeps only the students who have that group.
     *
     * @return Collection<int, array{
     *     student: Student, enrollment: Enrollment, is_new: bool,
     *     groups: list<array{id: int, name: string}>,
     *     heads: list<array{head: string, amount: float, via: string}>,
     *     one_off: list<array{head: string, amount: float}>,
     *     annual: float, payable: float, paid: float, due: float, balance: float
     * }>
     */
    public function rows(
        AcademicSession $s,
        ?int $classId = null,
        ?int $sectionId = null,
        string $search = '',
        ?int $groupId = null,
        string $show = 'all',
        ?int $companyId = null,
    ): Collection {
        $rows = $this->build($s, $classId, $sectionId, $search, $groupId, $companyId);

        $rows = match ($show) {
            'none' => $rows->reject(fn (array $row) => $row['_assigned']),
            'some' => $rows->filter(fn (array $row) => $row['_assigned']),
            default => $rows,
        };

        return $rows
            ->map(function (array $row) {
                unset($row['_assigned']);

                return $row;
            })
            ->values();
    }

    /**
     * The same roll added up: how many students, how many carry a fee, and
     * what they are billed, have paid and owe now.
     *
     * @return array{students: int, with_fees: int, without: int, annual: float, payable: float, paid: float, due: float}
     */
    public function totals(
        AcademicSession $s,
        ?int $classId = null,
        ?int $sectionId = null,
        string $search = '',
        ?int $groupId = null,
        ?int $companyId = null,
    ): array {
        $rows = $this->build($s, $classId, $sectionId, $search, $groupId, $companyId);
        $with = $rows->filter(fn (array $row) => $row['_assigned'])->count();

        return [
            'students' => $rows->count(),
            'with_fees' => $with,
            'without' => $rows->count() - $with,
            'annual' => Money::paise((float) $rows->sum('annual')),
            'payable' => Money::paise((float) $rows->sum('payable')),
            'paid' => Money::paise((float) $rows->sum('paid')),
            'due' => Money::paise((float) $rows->sum('due')),
        ];
    }

    /**
     * The dashboard's fee card (owner, 2026-11-24: every figure agrees): what
     * the students on the roll (Enrollment::onRoll) were billed, have paid and
     * still owe this session, from one line set - every bill line not
     * cancelled, one-off lines included - in one query, so the three figures
     * can be set against each other. The same reading as rows() / totals().
     *
     * `owed` is an open line's positive ledger balance (Fee dues' reading);
     * `late` is the owed money of students whose oldest unpaid due date is
     * more than 30 days back, the way Fee dues ages a student. `fines` are
     * posted fines still standing (owed, never billed), and `other` is what
     * closes the sum: billed + fines - collected - owed = other (concessions,
     * waivers, RTE, written off, carried).
     *
     * @param  list<int>|null  $studentIds  only these students (a company filter); null = everybody
     * @return array{billed: float, collected: float, owed: float, late: float, late_students: int, fines: float, other: float}
     */
    public function rollFigures(AcademicSession $s, ?array $studentIds = null, ?Carbon $on = null): array
    {
        $on = ($on ?? Carbon::today())->copy()->startOfDay();
        $students = $this->studentFigures($s, $studentIds);

        $late = $students->filter(function (object $row) use ($on) {
            if ($row->oldest_due === null || (float) $row->owed <= 0) {
                return false;
            }

            // Fee dues' buckets: "0-30" is not late, 31 days on is.
            return (int) Carbon::parse($row->oldest_due)->diffInDays($on, false) > 30;
        });

        $billed = Money::paise((float) $students->sum('billed'));
        $collected = Money::paise((float) $students->sum('collected'));
        $owed = Money::paise((float) $students->sum('owed'));
        $fines = Money::paise((float) $students->sum('fines'));

        return [
            'billed' => $billed,
            'collected' => $collected,
            'owed' => $owed,
            'late' => Money::paise((float) $late->sum('owed')),
            'late_students' => $late->count(),
            'fines' => $fines,
            'other' => Money::paise($billed + $fines - $collected - $owed),
        ];
    }

    /**
     * rollFigures() a student at a time: what each student on the roll was
     * billed, has paid, owes and was fined, in one query - the same reading
     * as rows() / totals() (`billed` is their `annual`, `collected` their
     * `paid`) without building a row per student, which takes seconds for a
     * whole school (Accounts -> Analysis, owner 2026-12-04).
     *
     * @param  list<int>|null  $studentIds  only these students; null = everybody on the roll
     * @return Collection<int, object{student_id: int, billed: string, collected: string, fines: string, owed: string, oldest_due: ?string}>
     */
    public function studentFigures(AcademicSession $s, ?array $studentIds = null): Collection
    {
        $reversed = 'EXISTS (SELECT 1 FROM fee_ledger_entries AS r WHERE r.reversal_of_id = fee_ledger_entries.id)';

        // Per line: the balance (every entry), payments and fines still standing.
        $perLine = FeeLedgerEntry::query()
            ->whereNotNull('fee_demand_id')
            ->selectRaw(
                'fee_demand_id, SUM(amount) AS balance, '
                ."SUM(CASE WHEN type = ? AND NOT {$reversed} THEN amount ELSE 0 END) AS paid, "
                ."SUM(CASE WHEN type = ? AND NOT {$reversed} THEN amount ELSE 0 END) AS fines",
                [FeeLedgerEntry::PAYMENT, FeeLedgerEntry::FINE],
            )
            ->groupBy('fee_demand_id')
            ->toBase();

        $owing = "fee_demands.status = '".FeeDemand::OPEN."' AND b.balance > 0";

        $students = FeeDemand::query()
            ->leftJoinSub($perLine, 'b', 'b.fee_demand_id', '=', 'fee_demands.id')
            ->where('fee_demands.academic_session_id', $s->id)
            ->where('fee_demands.status', '!=', FeeDemand::CANCELLED)
            ->whereIn('fee_demands.student_id', Enrollment::query()->onRoll($s->id)->select('student_id'))
            ->when($studentIds !== null, fn ($q) => $q->whereIn('fee_demands.student_id', $studentIds ?: [0]))
            ->groupBy('fee_demands.student_id')
            ->selectRaw(
                'fee_demands.student_id, SUM(fee_demands.gross_amount) AS billed, '
                .'-SUM(COALESCE(b.paid, 0)) AS collected, SUM(COALESCE(b.fines, 0)) AS fines, '
                ."SUM(CASE WHEN {$owing} THEN b.balance ELSE 0 END) AS owed, "
                ."MIN(CASE WHEN {$owing} THEN fee_demands.due_date END) AS oldest_due",
            )
            ->toBase()
            ->get();

        return $students;
    }

    // -------------------------------------------------------------- internal

    /**
     * Every row, sorted, each still carrying `_assigned` (any active
     * assignment at all) for the show filter and the totals.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function build(AcademicSession $s, ?int $classId, ?int $sectionId, string $search, ?int $groupId, ?int $companyId = null): Collection
    {
        // Only one school's (accounts company's) students - multi-company plan
        // §4.4; null, or not an active company, is everybody.
        $companyId = app(FeeCompanyService::class)->validFilter($companyId);

        // The one roll rule every count uses (Enrollment::onRoll): no LWTC,
        // TC taken or removed student, so these totals agree with the
        // dashboard's fee card and "Students enrolled".
        $roll = Enrollment::query()
            ->onRoll($s->id)
            ->when($companyId !== null, fn ($q) => app(FeeCompanyService::class)->constrainStudents($q, 'enrollments.student_id', [(int) $companyId]))
            ->when($classId, fn ($q) => $q->where('school_class_id', $classId))
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->whereHas('student', fn ($q) => $q->search($search))
            ->with(['student.photo', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null);

        if ($roll->isEmpty()) {
            return collect();
        }

        $studentIds = $roll->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $assignments = FeeAssignment::query()
            ->where('academic_session_id', $s->id)
            ->whereIn('student_id', $studentIds)
            ->active()
            ->with(['version.structure', 'group'])
            ->orderBy('id')
            ->get();

        $demands = $this->demands($s, $assignments);
        $oneOffs = $this->oneOffDemands($s, $studentIds)->groupBy('student_id');
        $money = $this->ledger($s, $studentIds);
        // Payable: the one calculation every fee page shows (owner, 2026-12-15).
        $payable = app(FeeStandingFigures::class)->charged((int) $s->id, $studentIds);
        $groupOrder = $this->groupHeadOrder($assignments);
        $newcomers = $this->newAdmissions($s, $roll);
        $today = Carbon::today();

        $byStudent = $assignments->groupBy('student_id');
        $demandsByAssignment = $demands->groupBy('fee_assignment_id');

        $rows = $roll->map(function (Enrollment $enrollment) use ($byStudent, $demandsByAssignment, $oneOffs, $money, $groupOrder, $newcomers, $today, $payable) {
            /** @var Student $student */
            $student = $enrollment->student;

            /** @var Collection<int, FeeAssignment> $mine */
            $mine = $byStudent->get($student->id, collect());

            $groups = $mine
                ->map(fn (FeeAssignment $a) => $a->group)
                ->filter()
                ->unique('id')
                ->sortBy(fn (FeeGroup $g) => [(int) $g->sort_order, (string) $g->name])
                ->map(fn (FeeGroup $g) => ['id' => (int) $g->id, 'name' => (string) $g->name])
                ->values()
                ->all();

            $heads = [];
            $annual = 0.0;
            $paid = 0.0;
            $due = 0.0;
            $balance = 0.0;

            foreach ($mine as $assignment) {
                $via = $this->via($assignment);
                $rank = match (true) {
                    $assignment->fee_group_id !== null => 0,
                    $assignment->version->structure->isHeadWise() => 1,
                    default => 2,
                };

                /** @var Collection<int, FeeDemand> $lines */
                $lines = $demandsByAssignment->get($assignment->id, collect());

                foreach ($lines->groupBy('fee_head_id') as $headId => $headLines) {
                    $head = $headLines->first()->head;
                    $billed = Money::paise((float) $headLines->sum('gross_amount'));

                    $heads[] = [
                        'head' => (string) ($head?->name ?? ''),
                        'amount' => $billed,
                        'via' => $via,
                        'assignment_id' => (int) $assignment->id,
                        'group_id' => $assignment->fee_group_id !== null ? (int) $assignment->fee_group_id : null,
                        // Only for ordering; dropped below.
                        '_sort' => [
                            $rank,
                            $rank === 0 ? $this->groupSort($assignment->group) : [0, ''],
                            $via,
                            $groupOrder[(int) $assignment->fee_group_id][(int) $headId] ?? (int) ($head?->sort_order ?? 0),
                            (string) ($head?->name ?? ''),
                        ],
                    ];

                    $annual += $billed;
                }

                foreach ($lines as $line) {
                    $sums = $money->get($line->id);

                    if ($sums === null) {
                        continue;
                    }

                    $paid += $sums['paid'];

                    // The dues report's reading: an open line, owing more
                    // than nothing. A credit on one line is not set against
                    // another, and a written-off or carried line owes nothing
                    // here.
                    if ($line->status === FeeDemand::OPEN && $sums['balance'] > 0.004) {
                        $balance += $sums['balance'];

                        if ($line->due_date !== null && $line->due_date->lte($today)) {
                            $due += $sums['balance'];
                        }
                    }
                }
            }

            // One-off lines (no assignment: previous-year dues, transport,
            // library fines) are money the student owes like any other, so
            // they count in the totals - as on Fee dues. They stay out of
            // `heads`: those rows can be unassigned, a one-off line cannot.
            $other = [];
            foreach ($oneOffs->get($student->id, collect()) as $line) {
                $billed = Money::paise((float) $line->gross_amount);
                $other[] = ['head' => (string) ($line->head?->name ?? ''), 'amount' => $billed];
                $annual += $billed;
                $sums = $money->get($line->id);

                if ($sums === null) {
                    continue;
                }

                $paid += $sums['paid'];

                if ($line->status === FeeDemand::OPEN && $sums['balance'] > 0.004) {
                    $balance += $sums['balance'];

                    if ($line->due_date !== null && $line->due_date->lte($today)) {
                        $due += $sums['balance'];
                    }
                }
            }

            usort($heads, fn (array $a, array $b) => $a['_sort'] <=> $b['_sort']);

            return [
                'student' => $student,
                'enrollment' => $enrollment,
                'is_new' => isset($newcomers[(int) $student->id]),
                'groups' => $groups,
                'heads' => array_map(fn (array $h) => [
                    'head' => $h['head'], 'amount' => $h['amount'], 'via' => $h['via'],
                    'assignment_id' => $h['assignment_id'], 'group_id' => $h['group_id'],
                ], $heads),
                // Lines raised without an assignment, e.g. previous-year dues.
                'one_off' => $other,
                // Any fee collected from this student this session: nothing of
                // theirs can be unassigned until that receipt is cancelled.
                'has_payment' => $paid > 0.004,
                'annual' => Money::paise($annual),
                // Fees + late fee - concession - waive off (FeeStandingFigures).
                'payable' => (float) ($payable[(int) $student->id]['payable'] ?? 0.0),
                'paid' => Money::paise($paid),
                'due' => Money::paise($due),
                'balance' => Money::paise($balance),
                // Whether any active assignment exists - 'none' means none at
                // all, even one that has billed nothing yet.
                '_assigned' => $mine->isNotEmpty(),
            ];
        });

        if ($groupId !== null) {
            $rows = $rows->filter(fn (array $row) => in_array($groupId, array_column($row['groups'], 'id'), true));
        }

        return $rows
            ->sortBy(fn (array $row) => [
                (int) ($row['enrollment']->schoolClass?->sequence ?? 0),
                $row['enrollment']->section === null ? 1 : 0,
                (string) ($row['enrollment']->section?->name ?? ''),
                is_numeric($row['enrollment']->roll_no) ? (int) $row['enrollment']->roll_no : PHP_INT_MAX,
                $row['student']->fullName(),
            ])
            ->values();
    }

    /** Where a head came from, as the screen names it. */
    /**
     * Take a fee given by mistake back off a student - a whole group (every
     * head it brought), or one head given on its own, or an old price list.
     *
     * Only while the student has paid nothing this session: once a single
     * fee collection entry exists, nothing comes off until that receipt is
     * cancelled in Collect fees (a cancelled receipt's payments are reversed,
     * and then this works again). The charges are reversed, not deleted -
     * the ledger keeps the mistake and its correction.
     *
     * @return array{removed: int, label: string} heads taken off, and what they were
     */
    public function unassign(AcademicSession $s, int $studentId, int $assignmentId): array
    {
        app(FeeAssignmentService::class)->refuseIfClosed($s);

        $assignment = FeeAssignment::query()
            ->where('academic_session_id', $s->id)
            ->where('student_id', $studentId)
            ->active()
            ->with(['group', 'version.structure', 'student'])
            ->find($assignmentId);

        if ($assignment === null) {
            throw new DomainRefusal(__('That fee is not on this student this session any more.'));
        }

        $student = $assignment->student;

        $paid = FeeLedgerEntry::query()
            ->where('type', FeeLedgerEntry::PAYMENT)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('fee_ledger_entries as r')->whereColumn('r.reversal_of_id', 'fee_ledger_entries.id'))
            ->whereIn('fee_demand_id', FeeDemand::query()->select('id')
                ->where('academic_session_id', $s->id)
                ->where('student_id', $studentId))
            ->exists();

        if ($paid) {
            throw new DomainRefusal(__(
                ':student has a fee collection entry this session, so no fee can be unassigned. Cancel the receipt in Collect fees first.',
                [
                    'student' => $student?->fullName() ?? __('This student'),
                ],
            ));
        }

        // A group comes off whole: every head it brought.
        $targets = $assignment->fee_group_id !== null
            ? FeeAssignment::query()
                ->where('academic_session_id', $s->id)
                ->where('student_id', $studentId)
                ->where('fee_group_id', $assignment->fee_group_id)
                ->active()
                ->get()
            : collect([$assignment]);

        $label = match (true) {
            $assignment->fee_group_id !== null => (string) ($assignment->group?->name ?? __('the fee group')),
            $this->via($assignment) === self::GIVEN_ON_ITS_OWN => (string) ($assignment->version->lines()->with('head')->first()?->head?->name ?? __('the fee')),
            default => (string) $assignment->version->structure->name,
        };

        $reason = 'Unassigned on Who pays what by '.(auth()->user()?->name ?? 'the office');
        $ledger = app(FeeLedgerService::class);

        DB::transaction(function () use ($targets, $ledger, $reason) {
            foreach ($targets as $target) {
                $ledger->cancelAssignment($target, $reason);
            }
        });

        return ['removed' => $targets->count(), 'label' => $label];
    }

    private function via(FeeAssignment $assignment): string
    {
        if ($assignment->fee_group_id !== null) {
            return (string) ($assignment->group?->name ?? __('Fee group'));
        }

        $structure = $assignment->version->structure;

        return $structure->isHeadWise() ? self::GIVEN_ON_ITS_OWN : (string) $structure->name;
    }

    /** @return array{0: int, 1: string} */
    private function groupSort(?FeeGroup $group): array
    {
        return [(int) ($group?->sort_order ?? 0), (string) ($group?->name ?? '')];
    }

    /**
     * The bill lines these assignments raised, cancelled ones left out, each
     * with its head. One query for the lines, one for the heads.
     *
     * @param  Collection<int, FeeAssignment>  $assignments
     * @return Collection<int, FeeDemand>
     */
    private function demands(AcademicSession $s, Collection $assignments): Collection
    {
        if ($assignments->isEmpty()) {
            return collect();
        }

        return FeeDemand::query()
            ->where('academic_session_id', $s->id)
            ->whereIn('fee_assignment_id', $assignments->pluck('id'))
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with('head')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get(['id', 'fee_assignment_id', 'student_id', 'fee_head_id', 'gross_amount', 'status', 'due_date']);
    }

    /**
     * Lines raised without a fee assignment (FeeOneOffChargeService, the
     * library, previous-year dues), cancelled ones left out.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, FeeDemand>
     */
    private function oneOffDemands(AcademicSession $s, array $studentIds): Collection
    {
        return FeeDemand::query()
            ->where('academic_session_id', $s->id)
            ->whereIn('student_id', $studentIds)
            ->whereNull('fee_assignment_id')
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with('head')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get(['id', 'fee_assignment_id', 'student_id', 'fee_head_id', 'gross_amount', 'status', 'due_date']);
    }

    /**
     * Per bill line: its ledger balance and the payments on it that still
     * stand, for every live line of these students - in one query.
     *
     * `balance` is the SUM of every entry, as FeeReportService::dues reads it.
     * `paid` leaves out a payment later reversed (a cancelled receipt), as
     * FeeCalculationService::paidSoFar does.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, array{balance: float, paid: float}>
     */
    private function ledger(AcademicSession $s, array $studentIds): Collection
    {
        $lines = FeeDemand::query()
            ->select('fee_demands.id')
            ->where('fee_demands.academic_session_id', $s->id)
            ->whereIn('fee_demands.student_id', $studentIds)
            ->where('fee_demands.status', '!=', FeeDemand::CANCELLED);

        return FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', $lines)
            ->selectRaw(
                'fee_demand_id, SUM(amount) AS balance, '
                .'SUM(CASE WHEN type = ? AND NOT EXISTS ('
                .'SELECT 1 FROM fee_ledger_entries AS r WHERE r.reversal_of_id = fee_ledger_entries.id'
                .') THEN amount ELSE 0 END) AS paid',
                [FeeLedgerEntry::PAYMENT],
            )
            ->groupBy('fee_demand_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->fee_demand_id => [
                'balance' => Money::paise((float) $row->balance),
                'paid' => Money::paise(abs((float) $row->paid)),
            ]]);
    }

    /**
     * Each group's heads in the group's own order: group id => head id => position.
     *
     * @param  Collection<int, FeeAssignment>  $assignments
     * @return array<int, array<int, int>>
     */
    private function groupHeadOrder(Collection $assignments): array
    {
        $groupIds = $assignments->pluck('fee_group_id')->filter()->unique()->values();

        if ($groupIds->isEmpty()) {
            return [];
        }

        $order = [];

        FeeGroupHead::query()
            ->whereIn('fee_group_id', $groupIds)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['fee_group_id', 'fee_head_id'])
            ->each(function (FeeGroupHead $gh) use (&$order) {
                $group = (int) $gh->fee_group_id;
                $order[$group][(int) $gh->fee_head_id] = count($order[$group] ?? []);
            });

        return $order;
    }

    /**
     * Which of these students are new admissions this session - the rule of
     * FeeLedgerService::isNewAdmission, read for the whole roll at once: an
     * admission date inside the session's window, and no enrolment in an
     * earlier session.
     *
     * @param  Collection<int, Enrollment>  $roll
     * @return array<int, true> student id => true
     */
    private function newAdmissions(AcademicSession $s, Collection $roll): array
    {
        $opens = $s->starts_on->copy()->subMonthsNoOverflow(FeeRules::NEW_ADMISSION_WINDOW_MONTHS)->startOfDay();

        $inWindow = $roll
            ->map(fn (Enrollment $e) => $e->student)
            ->filter(fn (?Student $st) => $st?->admission_date !== null
                && ! $st->admission_date->lt($opens)
                && ! $st->admission_date->gt($s->ends_on))
            ->map(fn (Student $st) => (int) $st->id)
            ->unique()
            ->values();

        if ($inWindow->isEmpty()) {
            return [];
        }

        $returning = Enrollment::query()
            ->whereIn('student_id', $inWindow)
            ->whereHas('academicSession', fn ($q) => $q->where('starts_on', '<', $s->starts_on))
            ->distinct()
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_fill_keys(array_values(array_diff($inWindow->all(), $returning)), true);
    }
}
