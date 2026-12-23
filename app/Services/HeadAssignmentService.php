<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\FeeStructure;
use App\Models\FeeStructureLine;
use App\Models\FeeStructureVersion;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fees given head by head (owner, 2026-09-25).
 *
 * Fees are no longer priced by class. The school keeps its fee heads and its
 * instalment plans. Each head carries its own amount, set in Fee setup, step
 * 1; the admin picks heads and gives them to the students they selected, at
 * that amount - the same to everybody in the batch. A head with no amount set
 * is refused. One student can carry several heads.
 *
 * Underneath, each head at one amount on one plan is an ordinary **published,
 * immutable, single-line add-on version** (`fee_structures.origin = HEAD`),
 * and each student given it is an ordinary FeeAssignment billed by
 * FeeLedgerService::raiseDemands. So receipts, dues, the collect screen and
 * every report keep working unchanged, and ADR-011 holds: a price once billed
 * never changes - a different amount is a different version.
 *
 * Old class price lists, and bills already raised on them, are left exactly
 * as they are.
 */
class HeadAssignmentService
{
    public function __construct(
        private readonly FeeLedgerService $ledger,
        private readonly FeeStructureService $structures,
        private readonly FeeAssignmentService $assignments,
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly FeeCalculationService $calculator,
    ) {}

    /**
     * The amount set on each of these heads in Fee setup, step 1 - what the
     * screen shows beside a head and passes back to `assign`. A head with no
     * amount set is left out.
     *
     * @param  list<int|string>  $headIds
     * @return array<int, float> head id => amount
     */
    public function amountsFor(array $headIds): array
    {
        if ($headIds === []) {
            return [];
        }

        return FeeHead::query()
            ->whereIn('id', array_map('intval', $headIds))
            ->whereNotNull('amount')
            ->get(['id', 'amount'])
            ->mapWithKeys(fn (FeeHead $head) => [(int) $head->id => Money::paise((float) $head->amount)])
            ->all();
    }

    /**
     * Every head the school charges for, in its own order.
     *
     * `amount` and `plan` are the ones set in Fee setup, step 1 - a year's
     * worth (or the one-time amount of a charge-once head) and the plan whose
     * dates it falls due on; each null until somebody sets it. `ready` says a
     * head can be assigned: an amount above ₹0 and a plan with every
     * instalment dated in the current session.
     *
     * @return Collection<int, array{id: int, name: string, kind: ?string, charge_once: bool, applies_to: string, amount: ?float, plan_id: ?int, plan: ?string, ready: bool}>
     */
    public function heads(): Collection
    {
        $session = $this->context->session();
        $dated = $session === null ? [] : $this->datedPlanIds($session);

        return FeeHead::query()
            ->where('is_active', true)
            ->chargeable()
            ->with('plan')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (FeeHead $head) => [
                'id' => (int) $head->id,
                'name' => (string) $head->name,
                'kind' => $head->lookupLabel('kind_code'),
                'charge_once' => (bool) $head->charge_once,
                'applies_to' => (string) ($head->applies_to ?? FeeHead::FOR_EVERYONE),
                'amount' => $head->amount === null ? null : Money::paise((float) $head->amount),
                'plan_id' => $head->fee_plan_id === null ? null : (int) $head->fee_plan_id,
                'plan' => $this->planOf($head)?->name,
                'ready' => $this->notReadyReason($head, $dated) === null,
            ])
            ->values();
    }

    /**
     * One head as "Assign to students" shows it: its amount and its dates,
     * read-only - both are set in Fee setup, step 1.
     *
     * `instalments` is the plain split of the amount over the plan's dates -
     * FeeLedgerService::planDemands through `preview`, so it is what a
     * student on the roll all year is billed. Empty when the head is not
     * ready, and `not_ready_reason` says why.
     *
     * @return array{
     *     id: int, name: string, amount: ?float, charge_once: bool, applies_to: string,
     *     plan: ?string, ready: bool,
     *     instalments: list<array{name: string, due_date: string, amount: float}>,
     *     annual: float, not_ready_reason: ?string
     * }
     */
    public function headSummary(AcademicSession $session, int $headId): array
    {
        $head = $this->activeHead($headId);
        $reason = $this->notReadyReason($head, $this->datedPlanIds($session));
        $amount = $head->amount === null ? null : Money::paise((float) $head->amount);

        $instalments = [];
        $annual = $amount ?? 0.0;

        if ($reason === null && $amount !== null && $head->fee_plan_id !== null) {
            $preview = $this->preview($session, [$head->id => $amount], (int) $head->fee_plan_id);

            $instalments = array_map(fn (array $i) => [
                'name' => $i['name'],
                'due_date' => $i['due_date'],
                'amount' => $i['amount'],
            ], $preview['instalments']);
            $annual = $preview['annual'];
        }

        return [
            'id' => (int) $head->id,
            'name' => (string) $head->name,
            'amount' => $amount,
            'charge_once' => (bool) $head->charge_once,
            'applies_to' => (string) ($head->applies_to ?? FeeHead::FOR_EVERYONE),
            'plan' => $this->planOf($head)?->name,
            'ready' => $reason === null,
            'instalments' => $instalments,
            'annual' => $annual,
            'not_ready_reason' => $reason,
        ];
    }

    /**
     * The plans a head can be given on: active, with every instalment dated
     * for this session - an undated one would be refused at billing anyway.
     *
     * @return Collection<int, array{id: int, name: string, cycle: string, instalments: int, first_due: ?string}>
     */
    public function plans(AcademicSession $session): Collection
    {
        $plans = FeePlan::query()->where('is_active', true)->orderBy('name')->get();

        $dates = FeePlanInstalment::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('fee_plan_id', $plans->pluck('id'))
            ->whereNotNull('due_date')
            ->orderBy('seq')
            ->get()
            ->groupBy('fee_plan_id');

        return $plans
            ->filter(fn (FeePlan $plan) => $dates->get($plan->id, collect())->pluck('seq')->unique()->count() >= $plan->instalment_count)
            ->map(fn (FeePlan $plan) => [
                'id' => (int) $plan->id,
                'name' => (string) $plan->name,
                'cycle' => (string) $plan->cycle,
                'instalments' => (int) $plan->instalment_count,
                'first_due' => $dates->get($plan->id)?->min('due_date')?->toDateString(),
            ])
            ->values();
    }

    /**
     * What these heads at these amounts would bill, without writing anything.
     *
     * With a student, their own bill: the new-admission window and each
     * head's applies-to, a mid-year joiner billed from the instalment they
     * join in, a once-a-year head moved there. Without one, the plain split
     * of every head. Either way it is FeeLedgerService::planDemands - the rows
     * `assign` will then write - so the confirm dialog and the bill agree.
     *
     * @param  array<int|string, mixed>  $amounts  head id => yearly amount (a charge-once head: the one-time amount)
     * @return array{
     *     instalments: list<array{name: string, due_date: string, amount: float, lines: list<array{head: string, amount: float}>}>,
     *     annual: float, per_head: array<int, float>, skipped_heads: list<string>
     * }
     */
    public function preview(AcademicSession $session, array $amounts, int $planId, ?Student $student = null): array
    {
        $heads = $this->resolveHeads($amounts);
        $plan = $this->resolvePlan($session, $planId);

        $version = $this->unsaved($session, $plan, $heads);
        $rows = $this->ledger->planDemands($version, $student, $student === null ? null : $session, everyHead: true);

        // Each instalment's lines in the order the heads were picked - a
        // once-a-year head moved to a joiner's instalment included.
        $order = array_flip($heads->keys()->all());
        usort($rows, fn (array $a, array $b) => [$a['seq'], $order[$a['head']->id] ?? 0] <=> [$b['seq'], $order[$b['head']->id] ?? 0]);

        $bySeq = [];
        $perHead = [];

        foreach ($rows as $row) {
            if ($row['instalment'] === null || $row['due_date'] === null) {
                throw $this->ledger->undatedInstalment($row['seq'], $version);
            }

            $bySeq[$row['seq']] ??= [
                'name' => (string) $row['instalment']->name,
                'due_date' => $row['due_date']->toDateString(),
                'amount' => 0.0,
                'lines' => [],
            ];

            $bySeq[$row['seq']]['amount'] = Money::paise($bySeq[$row['seq']]['amount'] + $row['amount']);
            $bySeq[$row['seq']]['lines'][] = ['head' => (string) $row['head']->name, 'amount' => Money::paise($row['amount'])];

            $headId = (int) $row['head']->id;
            $perHead[$headId] = Money::paise(($perHead[$headId] ?? 0.0) + $row['amount']);
        }

        ksort($bySeq);
        $instalments = array_values($bySeq);

        // In the order the heads were picked, not the order they fall due.
        $perHead = $heads->keys()
            ->filter(fn (int $id) => isset($perHead[$id]))
            ->mapWithKeys(fn (int $id) => [$id => $perHead[$id]])
            ->all();

        $skipped = $heads
            ->reject(fn (array $h) => isset($perHead[$h['head']->id]))
            ->map(fn (array $h) => (string) $h['head']->name)
            ->values()
            ->all();

        return [
            'instalments' => $instalments,
            'annual' => Money::paise(array_sum(array_column($instalments, 'amount'))),
            'per_head' => $perHead,
            'skipped_heads' => $skipped,
        ];
    }

    /**
     * Give these heads, at these amounts, on this plan, to these students -
     * and bill them.
     *
     * One transaction per student, so one refusal does not undo the other
     * forty. A student who already has a head this session is skipped for it
     * and reported - never given it twice; a new amount means removing the
     * old one first. A head the student's old price list already charges is
     * skipped the same way, because that would be two bills for one fee. A
     * head that bills them nothing (an admission fee to a child who has been
     * here since Nursery) is skipped with the reason, not left as an empty
     * assignment.
     *
     * @param  list<int|string>  $studentIds
     * @param  array<int|string, mixed>  $amounts  head id => yearly amount
     * @return array{assigned: int, heads: int, skipped: list<array{student: string, head: string, reason: string}>}
     */
    public function assign(AcademicSession $session, array $studentIds, array $amounts, int $planId, ?string $note = null): array
    {
        $this->assignments->refuseIfClosed($session);

        $heads = $this->resolveHeads($amounts);
        $plan = $this->resolvePlan($session, $planId);
        $note = $this->note($note);

        $studentIds = array_values(array_unique(array_map('intval', $studentIds)));

        if ($studentIds === []) {
            throw DomainRefusal::forField('students', __('Pick at least one student.'));
        }

        $roll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->whereIn('student_id', $studentIds)
            ->pluck('id', 'student_id');

        $missing = array_diff($studentIds, $roll->keys()->map(fn ($id) => (int) $id)->all());

        if ($missing !== []) {
            $names = Student::whereIn('id', $missing)->get()->map(fn (Student $s) => $s->fullName())->filter()->values();

            throw DomainRefusal::forField('students', $names->isEmpty()
                ? __('One of the students picked is not on the roll this session.')
                : ($names->count() === 1
                    ? __(':names is not on the roll this session.', ['names' => $names->join(', ', ' and ')])
                    : __(':names are not on the roll this session.', ['names' => $names->join(', ', ' and ')])));
        }

        $postedOn = $this->assignments->asAt($session)->toDateString();
        $result = ['assigned' => 0, 'heads' => 0, 'skipped' => []];

        $students = Student::whereIn('id', $studentIds)->orderBy('first_name')->orderBy('last_name')->get();

        foreach ($students as $student) {
            $enrollmentId = (int) $roll->get($student->id);

            try {
                [$given, $skipped] = DB::transaction(
                    fn () => $this->assignOne($session, $student, $enrollmentId, $heads, $plan, $note, $postedOn),
                );
            } catch (DomainRefusal $refusal) {
                foreach ($heads as $h) {
                    $result['skipped'][] = ['student' => $student->fullName(), 'head' => (string) $h['head']->name, 'reason' => $refusal->getMessage()];
                }

                continue;
            } catch (UniqueConstraintViolationException) {
                // The next desk gave them this a moment ago and won; their
                // whole transaction here rolled back, so nothing was doubled.
                foreach ($heads as $h) {
                    $result['skipped'][] = ['student' => $student->fullName(), 'head' => (string) $h['head']->name, 'reason' => __('Somebody else was assigning fees to this student at the same moment. Check their heads and try again.')];
                }

                continue;
            }

            if ($given > 0) {
                $result['assigned']++;
                $result['heads'] += $given;
            }

            array_push($result['skipped'], ...$skipped);
        }

        return $result;
    }

    /**
     * The students on the roll this session and the heads each one carries.
     *
     * @return Collection<int, array{
     *     student: Student, enrollment: Enrollment, is_new: bool,
     *     heads: list<array{assignment_id: int, head_id: int, head: string, annual: float}>,
     *     annual: float, price_list: ?string
     * }>
     */
    public function roster(AcademicSession $session, ?int $classId = null, ?int $sectionId = null, string $search = '', ?int $headId = null): Collection
    {
        $roll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->when($classId, fn ($q) => $q->where('school_class_id', $classId))
            ->when($classId && $sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->whereHas('student', fn ($q) => $q->search($search))
            ->with(['student.photo', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null);

        $studentIds = $roll->pluck('student_id')->map(fn ($id) => (int) $id)->all();

        $live = $studentIds === [] ? collect() : FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $studentIds)
            ->active()
            ->with(['version.structure', 'version.lines.head'])
            ->withSum(['demands' => fn ($q) => $q->where('status', '!=', FeeDemand::CANCELLED)], 'gross_amount')
            ->orderBy('id')
            ->get()
            ->groupBy('student_id');

        $rows = $roll->map(function (Enrollment $enrollment) use ($session, $live) {
            /** @var Student $student */
            $student = $enrollment->student;
            $mine = $live->get($student->id, collect());

            $heads = $mine
                ->filter(fn (FeeAssignment $a) => $a->version->structure->isHeadWise())
                ->map(fn (FeeAssignment $a) => $this->headRow($a))
                ->filter()
                ->values()
                ->all();

            $priceList = $mine->first(fn (FeeAssignment $a) => ! $a->version->structure->is_addon);

            return [
                'student' => $student,
                'enrollment' => $enrollment,
                'is_new' => $this->ledger->isNewAdmission($student, $session),
                'heads' => $heads,
                'annual' => Money::paise(array_sum(array_column($heads, 'annual'))),
                'price_list' => $priceList?->version->structure->name,
            ];
        });

        if ($headId !== null) {
            $rows = $rows->filter(fn (array $row) => in_array($headId, array_column($row['heads'], 'head_id'), true));
        }

        return $rows
            ->sortBy(fn (array $row) => [
                (int) ($row['enrollment']->schoolClass?->sequence ?? 0),
                $row['enrollment']->section === null ? 1 : 0,
                (string) ($row['enrollment']->section?->name ?? ''),
                $row['enrollment']->roll_no === null ? PHP_INT_MAX : (int) $row['enrollment']->roll_no,
                $row['student']->fullName(),
            ])
            ->values();
    }

    /**
     * One student's heads this session, with what each has billed and what
     * has been paid on it.
     *
     * @return Collection<int, array{assignment_id: int, head_id: int, head: string, annual: float, billed: float, paid: float, plan: string, assigned_on: string}>
     */
    public function headsFor(AcademicSession $session, int $studentId): Collection
    {
        $assignments = FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->where('student_id', $studentId)
            ->active()
            ->whereHas('version.structure', fn ($q) => $q->headWise())
            ->with(['version.structure.plan', 'version.lines.head'])
            ->withSum(['demands' => fn ($q) => $q->where('status', '!=', FeeDemand::CANCELLED)], 'gross_amount')
            ->orderBy('id')
            ->get();

        $demandToAssignment = FeeDemand::query()
            ->whereIn('fee_assignment_id', $assignments->pluck('id'))
            ->pluck('fee_assignment_id', 'id');

        // Money received and not handed back by a cancelled receipt - the same
        // reading as FeeCalculationService::paidSoFar, in one query.
        $paid = FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', $demandToAssignment->keys())
            ->ofType(FeeLedgerEntry::PAYMENT)
            ->whereDoesntHave('reversedBy')
            ->get(['fee_demand_id', 'amount'])
            ->groupBy(fn (FeeLedgerEntry $e) => (int) $demandToAssignment->get($e->fee_demand_id))
            ->map(fn (Collection $entries) => Money::paise(abs((float) $entries->sum('amount'))));

        return $assignments
            ->map(function (FeeAssignment $a) use ($paid) {
                $row = $this->headRow($a);

                if ($row === null) {
                    return null;
                }

                return [
                    ...$row,
                    // The amount typed when it was given; `billed` is what this
                    // child was actually charged of it.
                    'annual' => Money::paise((float) $a->version->lines->sum('amount')),
                    'billed' => $row['annual'],
                    'paid' => (float) $paid->get($a->id, 0.0),
                    'plan' => (string) $a->version->structure->plan?->name,
                    'assigned_on' => $a->created_at?->toDateString() ?? '',
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Take a head off a student, for a reason. Its unpaid bill lines are
     * reversed, never deleted; refused once money has been taken on it.
     */
    public function removeHead(AcademicSession $session, int $assignmentId, string $reason): void
    {
        $this->assignments->refuseIfClosed($session);

        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why this fee is being taken off - it is kept with the record.'));
        }

        if (mb_strlen($reason) > 200) {
            throw DomainRefusal::forField('reason', __('Keep the reason under 200 characters.'));
        }

        $assignment = FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->active()
            ->whereHas('version.structure', fn ($q) => $q->headWise())
            ->find($assignmentId);

        if ($assignment === null) {
            throw new DomainRefusal(__('That fee is not on this student this session any more.'));
        }

        if ($assignment->fee_group_id !== null) {
            throw new DomainRefusal(__('This fee came with the fee group ":group". Take the group off instead.', ['group' => $assignment->group?->name ?? __('a fee group')]));
        }

        $this->ledger->cancelAssignment($assignment, $reason);
    }

    /**
     * The students on the roll this session, each with whether they have this
     * one head - what "Assign to students" lists with a tick box per student.
     *
     * "Has it" means an active assignment whose version has a line for this
     * head. A head-wise one can be unticked (`locked` false) until money is
     * taken on it. An old class price list that charges the head counts too,
     * but is always `locked`: it belongs to the list, not to this screen, and
     * `via_price_list` names it. So does a head that came with a fee group:
     * `via_group` names the group, which is where it is taken off.
     *
     * In class order, then section, then roll number, then name.
     *
     * @return Collection<int, array{
     *     student: Student, enrollment: Enrollment, category: ?string, house: ?string, gender: ?string,
     *     father: ?string, has: bool, assignment_id: ?int, amount: ?float, paid: float, locked: bool,
     *     via_price_list: ?string, via_group: ?string
     * }>
     */
    public function headRoster(
        AcademicSession $session,
        int $headId,
        ?int $classId = null,
        ?int $sectionId = null,
        ?string $categoryCode = null,
        ?int $houseId = null,
        string $search = '',
    ): Collection {
        $head = $this->activeHead($headId);

        $categoryId = null;

        if ($categoryCode !== null && $categoryCode !== '') {
            // An unknown category matches nobody, rather than everybody.
            if (! in_array($categoryCode, $this->lookups->codes('category'), true)) {
                return collect();
            }

            $categoryId = $this->lookups->id('category', $categoryCode);
        }

        $roll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->when($classId, fn ($q) => $q->where('school_class_id', $classId))
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->when($houseId, fn ($q) => $q->where('house_id', $houseId))
            ->whereHas('student', fn ($q) => $q->search($search)
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId)))
            ->with(['student.photo', 'student.father', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null);

        $holdings = $this->holdings($session, $head, $roll->pluck('student_id')->map(fn ($id) => (int) $id)->all());

        return $roll
            ->map(function (Enrollment $enrollment) use ($holdings) {
                /** @var Student $student */
                $student = $enrollment->student;
                $holding = $holdings->get((int) $student->id);

                return [
                    'student' => $student,
                    'enrollment' => $enrollment,
                    'category' => $student->lookupLabel('category_code'),
                    'house' => $enrollment->lookupLabel('house_code'),
                    'gender' => $student->lookupLabel('gender'),
                    'father' => $student->father?->name,
                    'has' => $holding !== null,
                    'assignment_id' => $holding['assignment_id'] ?? null,
                    'amount' => $holding['amount'] ?? null,
                    'paid' => $holding['paid'] ?? 0.0,
                    'locked' => $holding !== null && ($holding['money_taken'] || $holding['via_price_list'] !== null || $holding['via_group'] !== null),
                    'via_price_list' => $holding['via_price_list'] ?? null,
                    'via_group' => $holding['via_group'] ?? null,
                ];
            })
            ->sortBy(fn (array $row) => [
                (int) ($row['enrollment']->schoolClass?->sequence ?? 0),
                $row['enrollment']->section === null ? 1 : 0,
                (string) ($row['enrollment']->section?->name ?? ''),
                $this->rollOrder($row['enrollment']->roll_no),
                $row['student']->fullName(),
            ])
            ->values();
    }

    /**
     * How many students have each of these heads this session - an active
     * assignment whose version charges it, the same "has it" as headRoster.
     * Heads nobody has are left out. One query for the whole step 1 list.
     *
     * @param  list<int>  $headIds
     * @return array<int, int> head id => students
     */
    public function holderCounts(AcademicSession $session, array $headIds): array
    {
        if ($headIds === []) {
            return [];
        }

        return FeeAssignment::query()
            ->join('fee_structure_lines as line', 'line.fee_structure_version_id', '=', 'fee_assignments.fee_structure_version_id')
            ->where('fee_assignments.academic_session_id', $session->id)
            ->where('fee_assignments.status', FeeAssignment::ACTIVE)
            ->whereIn('line.fee_head_id', $headIds)
            ->where('line.amount', '>', 0)
            ->groupBy('line.fee_head_id')
            ->selectRaw('line.fee_head_id as head_id, COUNT(DISTINCT fee_assignments.student_id) as students')
            ->pluck('students', 'head_id')
            ->mapWithKeys(fn ($count, $headId) => [(int) $headId => (int) $count])
            ->all();
    }

    /**
     * Make the students listed on screen match the ticks, for one head.
     *
     * For each listed student: ticked and without the head - it is assigned
     * at the head's amount on the head's plan, and billed; unticked and with
     * it - it is taken off (unpaid bill lines reversed, never deleted), with
     * the reason "Unticked on Assign to students by ...". Everything else is
     * left alone, so a second identical sync changes nothing. A student not
     * listed is never touched - a filter hiding them is not an untick.
     *
     * One transaction per student, the student row locked, so two desks
     * syncing the same class take turns and one refusal does not undo the
     * other forty. Refused per student: taking a head off once money has been
     * taken on it, a head their old price list charges, a head that bills
     * them nothing (an admission fee to a continuing student).
     *
     * @param  list<int|string>  $listedIds  every student shown on screen
     * @param  list<int|string>  $tickedIds  those ticked among them
     * @return array{added: int, removed: int, unchanged: int, refused: list<array{student: string, reason: string}>}
     */
    public function sync(AcademicSession $session, int $headId, array $listedIds, array $tickedIds): array
    {
        $this->assignments->refuseIfClosed($session);

        $head = $this->activeHead($headId);
        $reason = $this->notReadyReason($head, $this->datedPlanIds($session));

        if ($reason !== null) {
            throw DomainRefusal::forField('head', __(':head cannot be assigned yet: :reason. Set it in Fee setup.', ['head' => $head->name, 'reason' => mb_strtolower($reason)]));
        }

        $amount = Money::paise((float) $head->amount);
        $plan = $this->resolvePlan($session, (int) $head->fee_plan_id);

        $listed = array_values(array_unique(array_filter(array_map('intval', $listedIds), fn (int $id) => $id > 0)));
        $ticked = array_flip(array_map('intval', $tickedIds));

        $result = ['added' => 0, 'removed' => 0, 'unchanged' => 0, 'refused' => []];

        if ($listed === []) {
            return $result;
        }

        $roll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->whereIn('student_id', $listed)
            ->pluck('id', 'student_id');

        $students = Student::whereIn('id', $listed)->orderBy('first_name')->orderBy('last_name')->get();
        $postedOn = $this->assignments->asAt($session)->toDateString();
        $by = trim((string) auth()->user()?->name);
        $untick = sprintf('Unticked on Assign to students by %s', $by !== '' ? $by : 'the system');

        foreach ($students as $student) {
            $enrollmentId = $roll->get($student->id);

            if ($enrollmentId === null) {
                $result['refused'][] = ['student' => $student->fullName(), 'reason' => __('Not on the roll this session.')];

                continue;
            }

            try {
                $outcome = DB::transaction(fn () => $this->syncOne(
                    $session, $student, (int) $enrollmentId, $head, $amount, $plan,
                    isset($ticked[(int) $student->id]), $postedOn, $untick,
                ));
            } catch (DomainRefusal $refusal) {
                $result['refused'][] = ['student' => $student->fullName(), 'reason' => $refusal->getMessage()];

                continue;
            } catch (UniqueConstraintViolationException) {
                // The next desk gave them this a moment ago and won; this
                // whole transaction rolled back, so nothing was doubled.
                $result['refused'][] = ['student' => $student->fullName(), 'reason' => __('Somebody else was assigning fees to this student at the same moment. Check and try again.')];

                continue;
            }

            $result[$outcome]++;
        }

        return $result;
    }

    // -------------------------------------------------------------- internal

    /**
     * Give one student the heads, inside the caller's transaction.
     *
     * @param  Collection<int, array{head: FeeHead, amount: float}>  $heads
     * @return array{0: int, 1: list<array{student: string, head: string, reason: string}>}
     */
    private function assignOne(
        AcademicSession $session,
        Student $student,
        int $enrollmentId,
        Collection $heads,
        FeePlan $plan,
        ?string $note,
        string $postedOn,
    ): array {
        // The student row is the lock: two desks giving this child fees at
        // the same moment take turns, so the "already has it" check holds.
        Student::query()->whereKey($student->id)->lockForUpdate()->first();

        $live = FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->where('student_id', $student->id)
            ->active()
            ->with(['version.structure', 'version.lines'])
            ->get();

        $given = 0;
        $skipped = [];
        $name = $student->fullName();

        foreach ($heads as $h) {
            /** @var FeeHead $head */
            $head = $h['head'];
            $holder = $live->first(fn (FeeAssignment $a) => $a->version->lines
                ->contains(fn (FeeStructureLine $l) => (int) $l->fee_head_id === (int) $head->id && (float) $l->amount > 0));

            if ($holder !== null) {
                $skipped[] = ['student' => $name, 'head' => (string) $head->name, 'reason' => $holder->version->structure->isHeadWise()
                    ? __('Already has :head at :amount. Remove it first to change the amount.', ['head' => $head->name, 'amount' => $this->rupees((float) $holder->version->lines->sum('amount'))])
                    : __('Already charged :head on the price list ":list".', ['head' => $head->name, 'list' => $holder->version->structure->name])];

                continue;
            }

            $version = $this->versionFor($session, $student, $head, $h['amount'], $plan);

            if ($this->ledger->planDemands($version, $student, $session) === []) {
                $skipped[] = ['student' => $name, 'head' => (string) $head->name, 'reason' => $this->nothingToBill($head)];

                continue;
            }

            $assignment = $this->ledger->assign($student, $version, FeeAssignment::MANUAL, $note, $enrollmentId);
            $this->ledger->raiseDemands($assignment, $postedOn);

            $given++;
        }

        // Concessions and any late fee on the new lines, now, so every page
        // shows the new bill at once (owner, 2026-11-24).
        if ($given > 0) {
            $this->calculator->refresh($student, now(), (int) $session->id);
        }

        return [$given, $skipped];
    }

    /**
     * The live head-wise version for this head, amount and plan that this
     * student can be put on - reused across batches, so a school giving the
     * bus fee to 300 children has one price, not 300. A student taken off it
     * earlier cannot go back on the same version (one row per student and
     * version), so they get a fresh one.
     *
     * Shared with FeeGroupService, which gives each head of a group through
     * exactly these versions. Call it inside the caller's transaction.
     */
    public function versionFor(AcademicSession $session, Student $student, FeeHead $head, float $amount, FeePlan $plan): FeeStructureVersion
    {
        $seq = $this->seqFor($head);

        $candidates = FeeStructureVersion::query()
            ->published()
            ->where('academic_session_id', $session->id)
            ->whereHas('structure', fn ($q) => $q->headWise()
                ->where('is_active', true)
                ->where('is_addon', true)
                ->where('fee_plan_id', $plan->id))
            ->whereHas('lines', fn ($q) => $q->where('fee_head_id', $head->id)
                ->where('amount', $amount)
                ->when($seq === null, fn ($q) => $q->whereNull('instalment_seq'), fn ($q) => $q->where('instalment_seq', $seq)))
            ->withCount('lines')
            ->with('structure.plan')
            ->orderBy('id')
            ->get()
            ->filter(fn (FeeStructureVersion $v) => (int) $v->lines_count === 1);

        if ($candidates->isNotEmpty()) {
            $taken = FeeAssignment::query()
                ->where('student_id', $student->id)
                ->where('academic_session_id', $session->id)
                ->whereIn('fee_structure_version_id', $candidates->pluck('id'))
                ->pluck('fee_structure_version_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $free = $candidates->first(fn (FeeStructureVersion $v) => ! in_array((int) $v->id, $taken, true));

            if ($free !== null) {
                return $free;
            }
        }

        $structure = $this->structures->saveStructure([
            // Unique per school, never shown: the name is what people read.
            'code' => 'HW'.$head->id.'-'.strtoupper(Str::random(6)),
            // The amount as a plain figure: the ₹ is the screen's to add -
            // a database on latin1 refuses it (live, 2026-10-16).
            'name' => Str::limit(sprintf('%s · %s · %s', $head->name, Money::group($amount, paise: fmod(round($amount * 100), 100.0) !== 0.0), $plan->name), 77),
            'fee_plan_id' => $plan->id,
            'is_addon' => true,
            'origin' => FeeStructure::ORIGIN_HEAD,
        ]);

        $version = $this->structures->draftVersion($structure, $session->starts_on, $session, 'Given head-wise to students');
        $this->structures->setLines($version, [['fee_head_id' => $head->id, 'amount' => $amount, 'instalment_seq' => $seq]]);

        return $this->structures->publish($version)->load('structure.plan');
    }

    /**
     * A version that is never saved - the question "what would these heads
     * bill on this plan" put to the same planner that billing uses.
     *
     * @param  Collection<int, array{head: FeeHead, amount: float}>  $heads
     */
    private function unsaved(AcademicSession $session, FeePlan $plan, Collection $heads): FeeStructureVersion
    {
        $structure = new FeeStructure([
            'name' => 'Head-wise fees',
            'fee_plan_id' => $plan->id,
            'is_addon' => true,
            'origin' => FeeStructure::ORIGIN_HEAD,
        ]);
        $structure->setRelation('plan', $plan);

        $version = new FeeStructureVersion([
            'academic_session_id' => $session->id,
            'effective_from' => $session->starts_on,
        ]);
        $version->setRelation('structure', $structure);
        $version->setRelation('lines', new EloquentCollection($heads->map(function (array $h) {
            $line = new FeeStructureLine([
                'fee_head_id' => $h['head']->id,
                'amount' => $h['amount'],
                'instalment_seq' => $this->seqFor($h['head']),
            ]);
            $line->setRelation('head', $h['head']);

            return $line;
        })->values()->all()));

        return $version;
    }

    /** A charge-once head sits on the first instalment - as publishSetup does. */
    private function seqFor(FeeHead $head): ?int
    {
        return $head->charge_once ? 1 : null;
    }

    /**
     * The heads picked, each with its amount - or a refusal.
     *
     * @param  array<int|string, mixed>  $amounts
     * @return Collection<int, array{head: FeeHead, amount: float}>
     */
    private function resolveHeads(array $amounts): Collection
    {
        if ($amounts === []) {
            throw DomainRefusal::forField('heads', __('Pick at least one fee head.'));
        }

        $heads = FeeHead::query()->whereIn('id', array_map('intval', array_keys($amounts)))->get()->keyBy('id');
        $resolved = collect();

        foreach ($amounts as $headId => $amount) {
            $head = $heads->get((int) $headId);

            if ($head === null) {
                throw DomainRefusal::forField('heads', __('That fee head does not exist in this school.'));
            }

            if (! $head->is_active) {
                throw DomainRefusal::forField('heads', __(':head is no longer in use, so it cannot be given to anybody.', ['head' => $head->name]));
            }

            $value = Money::parse($amount);

            if ($value === null) {
                throw DomainRefusal::forField("amounts.{$head->id}", __('Type the amount for :head in rupees.', ['head' => $head->name]));
            }

            if ($value <= 0) {
                throw DomainRefusal::forField("amounts.{$head->id}", __('Type an amount above ₹0 for :head.', ['head' => $head->name]));
            }

            if ($value > Money::MAX_FEE) {
                throw DomainRefusal::forField("amounts.{$head->id}", __(':amount for :head is more than any school fee. Check the amount.', ['amount' => $this->rupees($value), 'head' => $head->name]));
            }

            $resolved->put((int) $head->id, ['head' => $head, 'amount' => $value]);
        }

        return $resolved;
    }

    /**
     * An active plan with every instalment dated this session - or a refusal.
     * Shared with FeeGroupService.
     */
    public function resolvePlan(AcademicSession $session, int $planId): FeePlan
    {
        $plan = FeePlan::query()->where('is_active', true)->find($planId);

        if ($plan === null) {
            throw DomainRefusal::forField('planId', __('Pick an instalment plan.'));
        }

        $dated = FeePlanInstalment::query()
            ->where('fee_plan_id', $plan->id)
            ->where('academic_session_id', $session->id)
            ->whereNotNull('due_date')
            ->pluck('seq')
            ->map(fn ($seq) => (int) $seq)
            ->all();

        for ($seq = 1; $seq <= $plan->instalment_count; $seq++) {
            if (! in_array($seq, $dated, true)) {
                throw $this->ledger->undatedInstalment($seq, $this->unsaved($session, $plan, collect()));
            }
        }

        return $plan;
    }

    /**
     * A head row for a head-wise assignment: its one line's head, and what
     * it has billed this child (not the head's amount - a mid-year joiner is
     * billed less).
     *
     * @return array{assignment_id: int, head_id: int, head: string, annual: float}|null
     */
    private function headRow(FeeAssignment $assignment): ?array
    {
        $line = $assignment->version->lines->first();

        if ($line === null || $line->head === null) {
            return null;
        }

        return [
            'assignment_id' => (int) $assignment->id,
            'head_id' => (int) $line->fee_head_id,
            'head' => (string) $line->head->name,
            'annual' => Money::paise((float) $assignment->getAttribute('demands_sum_gross_amount')),
        ];
    }

    /** Why a head bills this student nothing. Shared with FeeGroupService. */
    public function nothingToBill(FeeHead $head): string
    {
        // Who pays, in the list's own words (by the head's id), and its board.
        return $head->forWhomLabel() !== null
            ? __(':head is for: :whom.', ['head' => $head->name, 'whom' => $head->forWhomLabel()])
            : __('Nothing of :head falls due for them on this plan.', ['head' => $head->name]);
    }

    private function note(?string $note): ?string
    {
        $note = trim((string) $note);

        if ($note === '') {
            return null;
        }

        if (mb_strlen($note) > 200) {
            throw DomainRefusal::forField('note', __('Keep the note under 200 characters.'));
        }

        return $note;
    }

    /**
     * One student's side of a sync, inside the caller's transaction.
     *
     * @return 'added'|'removed'|'unchanged'
     */
    private function syncOne(
        AcademicSession $session,
        Student $student,
        int $enrollmentId,
        FeeHead $head,
        float $amount,
        FeePlan $plan,
        bool $ticked,
        string $postedOn,
        string $reason,
    ): string {
        // The student row is the lock: two desks syncing this child at the
        // same moment take turns, so "has it" is read after the other wrote.
        Student::query()->whereKey($student->id)->lockForUpdate()->first();

        $holding = $this->holdings($session, $head, [(int) $student->id])->get((int) $student->id);

        if ($ticked) {
            if ($holding !== null) {
                return 'unchanged';
            }

            $version = $this->versionFor($session, $student, $head, $amount, $plan);

            if ($this->ledger->planDemands($version, $student, $session) === []) {
                throw new DomainRefusal($this->nothingToBill($head));
            }

            $assignment = $this->ledger->assign($student, $version, FeeAssignment::MANUAL, null, $enrollmentId);
            $this->ledger->raiseDemands($assignment, $postedOn);
            // As assignOne: every page shows the new bill at once (owner, 2026-11-24).
            $this->calculator->refresh($student, now(), (int) $session->id);

            return 'added';
        }

        if ($holding === null) {
            return 'unchanged';
        }

        if ($holding['via_price_list'] !== null) {
            throw new DomainRefusal(__(':head is charged on the price list ":list", so it cannot be taken off here.', ['head' => $head->name, 'list' => $holding['via_price_list']]));
        }

        if ($holding['via_group'] !== null) {
            throw new DomainRefusal(__(':head came with the fee group ":group". Take the group off instead.', ['head' => $head->name, 'group' => $holding['via_group']]));
        }

        if ($holding['money_taken']) {
            throw new DomainRefusal(__('Money has already been taken on :head, so it cannot be taken off here.', ['head' => $head->name]));
        }

        $assignment = FeeAssignment::query()->active()->find($holding['assignment_id']);

        if ($assignment === null) {
            return 'unchanged';
        }

        $this->ledger->cancelAssignment($assignment, $reason);

        return 'removed';
    }

    /**
     * Who among these students has this head this session, and on what.
     *
     * A head-wise assignment of the head comes first; failing that, an old
     * class price list with a line for it. `amount` is what they were billed
     * for it (bills not cancelled), `paid` the money received on it and not
     * handed back, and `money_taken` whether any payment was ever posted on
     * it - even one later reversed, which FeeLedgerService::cancelAssignment
     * refuses on too.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, array{assignment_id: int, amount: float, paid: float, money_taken: bool, via_price_list: ?string, via_group: ?string}>
     */
    private function holdings(AcademicSession $session, FeeHead $head, array $studentIds): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        $assignments = FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $studentIds)
            ->active()
            ->whereHas('version.lines', fn ($q) => $q->where('fee_head_id', $head->id)->where('amount', '>', 0))
            ->with(['version.structure', 'group'])
            ->orderBy('id')
            ->get();

        if ($assignments->isEmpty()) {
            return collect();
        }

        $demands = FeeDemand::query()
            ->whereIn('fee_assignment_id', $assignments->pluck('id'))
            ->where('fee_head_id', $head->id)
            ->get(['id', 'fee_assignment_id', 'gross_amount', 'status'])
            ->groupBy('fee_assignment_id');

        $payments = FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', $demands->flatten()->pluck('id'))
            ->ofType(FeeLedgerEntry::PAYMENT)
            ->withExists('reversedBy')
            ->get(['id', 'fee_demand_id', 'amount'])
            ->groupBy('fee_demand_id');

        return $assignments
            ->groupBy('student_id')
            ->mapWithKeys(function (Collection $mine, $studentId) use ($demands, $payments) {
                // Head-wise first: that is the one this screen can take off.
                /** @var FeeAssignment $a */
                $a = $mine->first(fn (FeeAssignment $x) => $x->version->structure->isHeadWise()) ?? $mine->first();

                /** @var Collection<int, FeeDemand> $own */
                $own = $demands->get($a->id, collect());
                $entries = $own->flatMap(fn (FeeDemand $d) => $payments->get($d->id, collect()));

                return [(int) $studentId => [
                    'assignment_id' => (int) $a->id,
                    'amount' => Money::paise((float) $own->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount')),
                    'paid' => Money::paise(abs((float) $entries->reject(fn (FeeLedgerEntry $e) => (bool) $e->getAttribute('reversed_by_exists'))->sum('amount'))),
                    'money_taken' => $entries->isNotEmpty(),
                    'via_price_list' => $a->version->structure->isHeadWise() ? null : (string) $a->version->structure->name,
                    'via_group' => $a->fee_group_id === null ? null : (string) ($a->group?->name ?? __('a fee group')),
                ]];
            });
    }

    /** An active head of this school - or a refusal on `head`. */
    private function activeHead(int $headId): FeeHead
    {
        $head = FeeHead::query()->where('is_active', true)->with('plan')->find($headId);

        if ($head === null) {
            throw DomainRefusal::forField('head', __('That fee head is not in use in this school.'));
        }

        return $head;
    }

    /**
     * Why this head cannot be assigned yet, or null when it can.
     *
     * @param  list<int>  $datedPlanIds  plans with every instalment dated this session
     */
    private function notReadyReason(FeeHead $head, array $datedPlanIds): ?string
    {
        if ($head->amount === null || (float) $head->amount <= 0) {
            return __('No amount set');
        }

        $plan = $this->planOf($head);

        if ($plan === null) {
            return __('No due dates chosen');
        }

        if (! in_array((int) $plan->id, $datedPlanIds, true)) {
            return __(':plan has no due dates in this session', ['plan' => $plan->name]);
        }

        return null;
    }

    /** The head's plan while it is in use; a retired plan is no plan. Shared with FeeGroupService. */
    public function planOf(FeeHead $head): ?FeePlan
    {
        $plan = $head->fee_plan_id === null ? null : $head->plan;

        return $plan !== null && $plan->is_active ? $plan : null;
    }

    /**
     * The plans with every instalment dated in this session. Shared with
     * FeeGroupService.
     *
     * @return list<int>
     */
    public function datedPlanIds(AcademicSession $session): array
    {
        return $this->plans($session)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Roll numbers in number order - "2" before "10"; none at the end. */
    private function rollOrder(mixed $rollNo): int
    {
        return is_numeric($rollNo) ? (int) $rollNo : PHP_INT_MAX;
    }

    /** "₹12,000", or "₹12,000.50" when there are paise. */
    private function rupees(float $amount): string
    {
        return Money::rupees($amount, paise: fmod(round($amount * 100), 100.0) !== 0.0);
    }
}
