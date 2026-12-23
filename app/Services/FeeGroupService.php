<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeChart;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeeGroupHead;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeStructureLine;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fee groups (owner, 2026-09-25) - "Fees Master" and "Fees Assign" of the
 * school's old ERP.
 *
 * A group ("CLASS (I-V) FEE") bundles several fee heads, each at its own
 * amount inside the group - the same head can cost differently in two
 * groups; the head's own amount is only the default offered when it is
 * added. Students are given a whole group: one group, a class or section,
 * the students ticked, Save.
 *
 * Underneath, each head of the group is given exactly as a head given on its
 * own is (HeadAssignmentService): an ordinary published, immutable,
 * single-line add-on version at that amount on the head's plan, reused when
 * identical, and one FeeAssignment per head - with `fee_group_id` set, so the
 * group reads and comes off as one. Billing, receipts, dues and reports need
 * no second path, and ADR-011 holds: changing an amount in the group touches
 * nothing already billed.
 *
 * **Class-wise** (owner, 2026-10-13): a group may name the classes it is for
 * (fee_group_classes). One button then gives it to every student of those
 * classes (assignClasses, after classPreview), and a student admitted into
 * one of them, or moved into it, gets it on the spot (giveClassGroups). A
 * class never gets the same head from two groups - setClasses and
 * setGroupHead refuse that. A group with no class is given by ticks, as
 * before. Who pays a head (new admissions only, continuing only) is decided
 * where every bill is: FeeLedgerService::planDemands.
 *
 * **A fee chart per student** (owner, 2026-11-01): a class can be on several
 * fee charts (FeeChartService), each with its own class-linked group(s), and
 * each student follows one of them. Everything class-wise here applies one
 * rule: a class-linked group G gives student S of class C its fees only when
 * chart(G, C) == chart(S) - the group's own chart, or the class's main chart,
 * against the student's chart, or the class's main chart. So no student ever
 * gets two charts' groups, and a school with one chart per class bills
 * exactly as before. changeStudentChart() moves students between a class's
 * charts - refused for a student once money was taken on the old fees.
 */
class FeeGroupService
{
    public function __construct(
        private readonly HeadAssignmentService $heads,
        private readonly FeeLedgerService $ledger,
        private readonly FeeAssignmentService $assignments,
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly FeeChartService $charts,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * The school's active groups, in their own order.
     *
     * `ready` says the group can be given to students: at least one head, an
     * amount above ₹0 for each, and each head on a plan dated in the session
     * (the current one when none is given); `not_ready_reason` says what is
     * missing. `assigned` counts the students who have it in that session
     * (the current one when none is given).
     *
     * @return Collection<int, array{
     *     id: int, name: string,
     *     heads: list<array{head_id: int, head: string, amount: float, plan: ?string, charge_once: bool}>,
     *     annual: float, ready: bool, not_ready_reason: ?string, assigned: int,
     *     classes: list<array{id: int, name: string}>
     * }>
     */
    public function groups(?AcademicSession $session = null): Collection
    {
        $readyIn = $session ?? $this->context->session();
        $dated = $readyIn === null ? [] : $this->heads->datedPlanIds($readyIn);

        $groups = FeeGroup::query()
            ->active()
            ->with(['heads' => fn ($q) => $q->with('plan'), 'classes'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $assigned = $readyIn === null || $groups->isEmpty() ? collect() : FeeAssignment::query()
            ->where('academic_session_id', $readyIn->id)
            ->whereIn('fee_group_id', $groups->pluck('id'))
            ->active()
            ->groupBy('fee_group_id')
            ->selectRaw('fee_group_id, COUNT(DISTINCT student_id) AS students')
            ->pluck('students', 'fee_group_id');

        return $groups
            ->map(function (FeeGroup $group) use ($dated, $assigned) {
                $heads = $this->headRows($group);
                $reason = $this->notReadyReason($group, $dated);

                return [
                    'id' => (int) $group->id,
                    'name' => (string) $group->name,
                    'heads' => $heads,
                    'annual' => Money::paise(array_sum(array_column($heads, 'amount'))),
                    'ready' => $reason === null,
                    'not_ready_reason' => $reason,
                    'assigned' => (int) $assigned->get($group->id, 0),
                    'classes' => $this->classRows($group),
                ];
            })
            ->values();
    }

    /**
     * Add a group, or rename one. The name is required, at most 80
     * characters, and unique among the school's active groups.
     *
     * @param  array<string, mixed>  $data  name; sort_order optional
     */
    public function saveGroup(array $data, ?FeeGroup $group = null): FeeGroup
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) ($data['name'] ?? ''))) ?? '';

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give the fee group a name, such as "CLASS (I-V) FEE".'));
        }

        if (mb_strlen($name) > 80) {
            throw DomainRefusal::forField('name', __('Keep the group name under 80 characters.'));
        }

        if ($group !== null && ! $group->is_active) {
            throw DomainRefusal::forField('group', __('":group" has been retired, so it cannot be changed.', ['group' => $group->name]));
        }

        $taken = FeeGroup::query()
            ->active()
            ->where('name', $name)
            ->when($group, fn ($q) => $q->whereKeyNot($group->id))
            ->exists();

        if ($taken) {
            throw DomainRefusal::forField('name', __('There is already a fee group called ":name".', ['name' => $name]));
        }

        $sortOrder = isset($data['sort_order']) && is_numeric($data['sort_order'])
            ? max(0, min(65535, (int) $data['sort_order']))
            : null;

        try {
            if ($group === null) {
                return FeeGroup::create([
                    'name' => $name,
                    'is_active' => true,
                    'sort_order' => $sortOrder ?? ((int) FeeGroup::query()->max('sort_order') + 1),
                ]);
            }

            $group->fill(['name' => $name]);

            if ($sortOrder !== null) {
                $group->sort_order = $sortOrder;
            }

            $group->save();

            return $group->refresh();
        } catch (UniqueConstraintViolationException) {
            // Another desk saved the same name a moment ago.
            throw DomainRefusal::forField('name', __('There is already a fee group called ":name".', ['name' => $name]));
        }
    }

    /**
     * Put a head in the group at an amount, or change its amount there.
     *
     * Added with no amount, it takes the head's own amount (Fee setup, step
     * 1). The amount may be typed as "12,000" or "₹12000"; it must be above
     * ₹0.
     *
     * The students who already have the group this session follow (owner,
     * 2026-11-18, spreadHeadChange()): an added head is billed to them, a
     * changed amount re-bills those who paid nothing on that head. Returns
     * what happened to them; null when nothing changed.
     *
     * @return array{changed: int, kept: int, refused: list<array{student: string, reason: string}>}|null
     */
    public function setGroupHead(FeeGroup $group, int $headId, string|float|null $amount = null): ?array
    {
        $group = $this->activeGroup((int) $group->id);

        $head = FeeHead::query()->find($headId);

        if ($head === null) {
            throw DomainRefusal::forField('head', __('That fee head does not exist in this school.'));
        }

        if (! $head->is_active) {
            throw DomainRefusal::forField('head', __(':head is no longer in use, so it cannot be put in a group.', ['head' => $head->name]));
        }

        // Chosen students only is never given by class (owner, 2026-10-13).
        if ($head->isForChosen() && $group->classes()->exists()) {
            throw DomainRefusal::forField('head', __(
                ':head is given only to students picked by hand (Who pays: Assign to students), so it cannot go in ":group", which is given by class. Use Pick students under the class fee chart instead.',
                [
                    'head' => $head->name,
                    'group' => $group->name,
                ],
            ));
        }

        $row = FeeGroupHead::query()->where('fee_group_id', $group->id)->where('fee_head_id', $head->id)->first();

        if ($amount === null || (is_string($amount) && trim($amount) === '')) {
            if ($row !== null) {
                return null;
            }

            if ($head->amount === null || (float) $head->amount <= 0) {
                throw DomainRefusal::forField('amount', __(':head has no amount set. Type its amount in this group.', ['head' => $head->name]));
            }

            $value = Money::paise((float) $head->amount);
        } else {
            $value = Money::parse($amount);

            if ($value === null) {
                throw DomainRefusal::forField('amount', __('Type the amount for :head in rupees.', ['head' => $head->name]));
            }

            if ($value <= 0) {
                throw DomainRefusal::forField('amount', __('Type an amount above ₹0 for :head.', ['head' => $head->name]));
            }

            if ($value > Money::MAX_FEE) {
                throw DomainRefusal::forField('amount', __(':amount for :head is more than any school fee. Check the amount.', ['amount' => $this->rupees($value), 'head' => $head->name]));
            }
        }

        if ($row !== null) {
            if (Money::same((float) $row->amount, $value)) {
                return null;
            }

            $row->update(['amount' => $value]);

            return $this->spreadHeadChange($group, (int) $head->id, self::CHANGE_AMOUNT);
        }

        // A class the group is for must not get this head from two groups.
        $this->refuseDoubleHeads($group, $group->classes()->pluck('school_classes.id')->map(fn ($id) => (int) $id)->values()->all(), [(int) $head->id]);

        try {
            FeeGroupHead::create([
                'fee_group_id' => $group->id,
                'fee_head_id' => $head->id,
                'amount' => $value,
                'sort_order' => (int) FeeGroupHead::query()->where('fee_group_id', $group->id)->max('sort_order') + 1,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Added by another desk a moment ago: set the amount on theirs.
            FeeGroupHead::query()->where('fee_group_id', $group->id)->where('fee_head_id', $head->id)
                ->first()?->update(['amount' => $value]);
        }

        return $this->spreadHeadChange($group, (int) $head->id, self::CHANGE_ADD);
    }

    /**
     * Take a head out of the group. The students who have the group this
     * session follow (owner, 2026-11-18, spreadHeadChange()): it comes off
     * those who paid nothing on it; those who did keep it as it is.
     *
     * @return array{changed: int, kept: int, refused: list<array{student: string, reason: string}>}
     */
    public function removeGroupHead(FeeGroup $group, int $headId): array
    {
        $group = $this->activeGroup((int) $group->id);

        FeeGroupHead::query()->where('fee_group_id', $group->id)->where('fee_head_id', $headId)->delete();

        return $this->spreadHeadChange($group, $headId, self::CHANGE_REMOVE);
    }

    /**
     * Remove a group. One never given to anybody, in any session, is deleted;
     * one that was is retired instead - kept, out of every list, its name
     * free for a new group - because its assignments still name it.
     */
    public function deleteGroup(FeeGroup $group): void
    {
        DB::transaction(function () use ($group) {
            $group = FeeGroup::query()->lockForUpdate()->find($group->id);

            if ($group === null) {
                return;
            }

            if (FeeAssignment::query()->where('fee_group_id', $group->id)->exists()) {
                $group->update(['is_active' => false]);

                return;
            }

            $group->delete();
        });
    }

    /**
     * One group as "Assign to students" shows it: its heads and amounts, and
     * the plain split of all of them over their plans' dates - each head at
     * its group amount on its own plan (HeadAssignmentService::preview, the
     * same planner billing uses), merged by due date. Empty when the group is
     * not ready, and `not_ready_reason` says why.
     *
     * @return array{
     *     id: int, name: string,
     *     heads: list<array{head_id: int, head: string, amount: float, plan: ?string, charge_once: bool}>,
     *     instalments: list<array{name: string, due_date: string, amount: float, lines: list<array{head: string, amount: float}>}>,
     *     annual: float, ready: bool, not_ready_reason: ?string
     * }
     */
    public function groupSummary(AcademicSession $session, int $groupId): array
    {
        $group = $this->activeGroup($groupId);
        $heads = $this->headRows($group);
        $reason = $this->notReadyReason($group, $this->heads->datedPlanIds($session));

        $byDate = [];

        if ($reason === null) {
            foreach ($group->heads as $head) {
                $preview = $this->heads->preview($session, [(int) $head->id => (float) $head->pivot->amount], (int) $head->fee_plan_id);

                foreach ($preview['instalments'] as $instalment) {
                    $date = $instalment['due_date'];

                    $byDate[$date] ??= ['name' => $instalment['name'], 'due_date' => $date, 'amount' => 0.0, 'lines' => []];
                    $byDate[$date]['amount'] = Money::paise($byDate[$date]['amount'] + $instalment['amount']);
                    array_push($byDate[$date]['lines'], ...$instalment['lines']);
                }
            }

            ksort($byDate);
        }

        $instalments = array_values($byDate);

        return [
            'id' => (int) $group->id,
            'name' => (string) $group->name,
            'heads' => $heads,
            'instalments' => $instalments,
            'annual' => $reason === null
                ? Money::paise(array_sum(array_column($instalments, 'amount')))
                : Money::paise(array_sum(array_column($heads, 'amount'))),
            'ready' => $reason === null,
            'not_ready_reason' => $reason,
        ];
    }

    /**
     * The students on the roll this session, each with whether they have this
     * group - what "Assign to students" lists with a tick box per student.
     *
     * `has`: an active assignment made by this group. `partial`: they have
     * it, but not every head of it that applies to them (one refused because
     * they had it from elsewhere, or a head added to the group since).
     * `amount` is what the group billed them, `paid` what was received on it
     * and not handed back, and `locked` whether money was ever taken on any
     * of it - then it cannot be unticked.
     *
     * In class order, then section, then roll number, then name.
     *
     * @return Collection<int, array{
     *     student: Student, enrollment: Enrollment, category: ?string, house: ?string, gender: ?string,
     *     father: ?string, has: bool, partial: bool, amount: ?float, paid: float, locked: bool,
     *     assignment_ids: list<int>
     * }>
     */
    public function groupRoster(
        AcademicSession $session,
        int $groupId,
        ?int $classId = null,
        ?int $sectionId = null,
        ?string $categoryCode = null,
        ?int $houseId = null,
        string $search = '',
    ): Collection {
        $group = $this->activeGroup($groupId);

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

        $holdings = $this->holdings($session, $group, $roll->pluck('student_id')->map(fn ($id) => (int) $id)->all());

        /** @var Collection<int, FeeHead> $groupHeads */
        $groupHeads = $group->heads;
        $everyoneOwes = $groupHeads->every(fn (FeeHead $h) => ($h->applies_to ?? FeeHead::FOR_EVERYONE) === FeeHead::FOR_EVERYONE && $h->board_id === null);

        return $roll
            ->map(function (Enrollment $enrollment) use ($holdings, $groupHeads, $everyoneOwes, $session) {
                /** @var Student $student */
                $student = $enrollment->student;
                $holding = $holdings->get((int) $student->id);

                $partial = false;

                if ($holding !== null) {
                    // Only the heads that apply to them: an admission fee in
                    // the group is not "missing" from a continuing student.
                    $isNew = ! $everyoneOwes && $this->ledger->isNewAdmission($student, $session);
                    $owed = $groupHeads
                        ->filter(fn (FeeHead $h) => $everyoneOwes || $h->appliesTo($isNew, $student))
                        ->map(fn (FeeHead $h) => (int) $h->id)
                        ->all();

                    $partial = array_diff($owed, $holding['head_ids']) !== [];
                }

                return [
                    'student' => $student,
                    'enrollment' => $enrollment,
                    'category' => $student->lookupLabel('category_code'),
                    'house' => $enrollment->lookupLabel('house_code'),
                    'gender' => $student->lookupLabel('gender'),
                    'father' => $student->father?->name,
                    'has' => $holding !== null,
                    'partial' => $partial,
                    'amount' => $holding['amount'] ?? null,
                    'paid' => $holding['paid'] ?? 0.0,
                    'locked' => $holding !== null && $holding['money_taken'],
                    'assignment_ids' => $holding['assignment_ids'] ?? [],
                ];
            })
            ->sortBy(fn (array $row) => [
                (int) ($row['enrollment']->schoolClass?->sequence ?? 0),
                $row['enrollment']->section === null ? 1 : 0,
                (string) ($row['enrollment']->section?->name ?? ''),
                is_numeric($row['enrollment']->roll_no) ? (int) $row['enrollment']->roll_no : PHP_INT_MAX,
                $row['student']->fullName(),
            ])
            ->values();
    }

    /**
     * Make the students listed on screen match the ticks, for one group.
     *
     * Ticked and without the group: every head of it is given at its group
     * amount on the head's plan, and billed. A head they already have from
     * elsewhere - another group, given on its own, an old class price list -
     * is skipped for them and reported, never billed twice; so is a head that
     * bills them nothing (an admission fee to a continuing student). Ticked
     * and with it: any head of the group they still lack and can be given
     * (one added to the group since) is added quietly; nothing is reported
     * again.
     *
     * Unticked and with it: every assignment of this group is taken off
     * (unpaid bill lines reversed, never deleted), with the reason "Unticked
     * on Assign to students by ...". Refused for the whole student once money
     * has been taken on any of them.
     *
     * A student not listed is never touched - a filter hiding them is not an
     * untick - and a second identical sync changes nothing. One transaction
     * per student, the student row locked, so two desks take turns and one
     * refusal does not undo the other forty.
     *
     * @param  list<int|string>  $listedIds  every student shown on screen
     * @param  list<int|string>  $tickedIds  those ticked among them
     * @return array{added: int, removed: int, unchanged: int, refused: list<array{student: string, reason: string}>}
     */
    public function syncGroup(AcademicSession $session, int $groupId, array $listedIds, array $tickedIds): array
    {
        $this->assignments->refuseIfClosed($session);

        $group = $this->activeGroup($groupId);
        $reason = $this->notReadyReason($group, $this->heads->datedPlanIds($session));

        if ($reason !== null) {
            throw DomainRefusal::forField('group', __(':group cannot be assigned yet: :reason.', ['group' => $group->name, 'reason' => $this->lowerFirst($reason)]));
        }

        $lines = $this->linesOf($session, $group);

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
                [$outcome, $refused] = DB::transaction(fn () => $this->syncOne(
                    $session, $student, (int) $enrollmentId, $group, $lines,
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

            if ($outcome !== null) {
                $result[$outcome]++;
            }

            array_push($result['refused'], ...$refused);
        }

        return $result;
    }

    // ------------------------------------------- a group's change, on its students

    /** A head put in a group. */
    public const CHANGE_ADD = 'add';

    /** A head's amount in a group changed. */
    public const CHANGE_AMOUNT = 'amount';

    /** A head taken out of a group. */
    public const CHANGE_REMOVE = 'remove';

    /**
     * Carry a change of a group's head to the students who already have the
     * group this session (owner, 2026-11-18: "jabtak student ka fees collect
     * nehi hota hai, tab tak fees head add karne se yea phir hata ne se us
     * student ke fees structure pe wo applicable ho"):
     *
     *   - added: every student with the group gets it, as a tick on Assign
     *     to students would give it (syncGroup) - not when they have the head
     *     from elsewhere, or it bills them nothing (an admission fee to a
     *     continuing student);
     *   - amount changed: the head's line is taken off and given again at the
     *     new amount;
     *   - taken out: the head's line is taken off (its entries reversed,
     *     never deleted).
     *
     * A student who paid on that head - or had it waived or let off at the
     * counter - keeps it exactly as it is, and is counted in `kept`. So does
     * a line split into parts, carried, or billed together with other heads.
     * Only the session given (the current one when none is), and only while
     * it is open.
     *
     * @return array{changed: int, kept: int, refused: list<array{student: string, reason: string}>}
     */
    public function spreadHeadChange(FeeGroup $group, int $headId, string $change, ?AcademicSession $session = null): array
    {
        $result = ['changed' => 0, 'kept' => 0, 'refused' => []];
        $session ??= $this->context->session();

        if ($session === null || $session->isClosed()) {
            return $result;
        }

        $group = $group->fresh(['heads']) ?? $group;

        if ($change === self::CHANGE_ADD) {
            $holders = $this->allGroupHolders($session, $group);

            if ($holders === [] || $this->notReadyReason($group, $this->heads->datedPlanIds($session)) !== null) {
                return $result;
            }

            $done = $this->syncGroup($session, (int) $group->id, $holders, $holders);
            $result['changed'] = $done['added'];
            $result['refused'] = $done['refused'];

            return $result;
        }

        $line = collect($this->linesOf($session, $group))->first(fn (array $l) => (int) $l['head']->id === $headId);

        if ($change === self::CHANGE_AMOUNT && $line === null) {
            return $result;
        }

        $headName = (string) ($line['head']->name ?? FeeHead::withTrashed()->whereKey($headId)->value('name'));
        $by = trim((string) auth()->user()?->name) ?: 'the system';
        $reason = $change === self::CHANGE_AMOUNT
            ? sprintf('Fee setup: %s in "%s" changed to %s by %s', $headName, $group->name, $this->rupees((float) $line['amount']), $by)
            : sprintf('Fee setup: %s taken out of "%s" by %s', $headName, $group->name, $by);
        $postedOn = $this->assignments->asAt($session)->toDateString();

        foreach ($this->headAssignments($session, $group, $headId) as $assignment) {
            if (! $this->canRedo($assignment)) {
                $result['kept']++;

                continue;
            }

            if ($change === self::CHANGE_AMOUNT && Money::same((float) $assignment->version->lines->first()->amount, (float) $line['amount'])) {
                continue;
            }

            /** @var Student $student */
            $student = $assignment->student;

            try {
                DB::transaction(function () use ($assignment, $student, $change, $line, $reason, $session, $group, $postedOn) {
                    // The student row is the lock, as on every sync.
                    Student::query()->whereKey($student->id)->lockForUpdate()->first();

                    $this->ledger->cancelAssignment($assignment, $reason);

                    if ($change !== self::CHANGE_AMOUNT) {
                        return;
                    }

                    $version = $this->heads->versionFor($session, $student, $line['head'], (float) $line['amount'], $line['plan']);

                    if ($this->ledger->planDemands($version, $student, $session) === []) {
                        return;
                    }

                    $again = $this->ledger->assign($student, $version, (string) ($assignment->source ?: FeeAssignment::MANUAL), null, $assignment->enrollment_id);
                    $again->update(['fee_group_id' => $group->id]);
                    $this->ledger->raiseDemands($again, $postedOn);
                });
            } catch (DomainRefusal $refusal) {
                $result['refused'][] = ['student' => $student->fullName(), 'reason' => $refusal->getMessage()];

                continue;
            }

            $result['changed']++;
        }

        return $result;
    }

    /**
     * What spreadHeadChange() would do, writing nothing - for the confirm
     * before a fee chart is saved. For an added head, $headId need not be in
     * the group yet.
     *
     * @return array{changed: int, kept: int}
     */
    public function headChangeImpact(FeeGroup $group, int $headId, string $change, ?float $amount = null, ?AcademicSession $session = null): array
    {
        $result = ['changed' => 0, 'kept' => 0];
        $session ??= $this->context->session();

        if ($session === null || $session->isClosed()) {
            return $result;
        }

        if ($change === self::CHANGE_ADD) {
            $result['changed'] = count($this->studentsLacking($session, $group, $headId));

            return $result;
        }

        foreach ($this->headAssignments($session, $group, $headId) as $assignment) {
            if (! $this->canRedo($assignment)) {
                $result['kept']++;
            } elseif ($change === self::CHANGE_REMOVE || $amount === null || ! Money::same((float) $assignment->version->lines->first()->amount, $amount)) {
                $result['changed']++;
            }
        }

        return $result;
    }

    /**
     * Bring every student who has a fee group in line with the group as it
     * is now (owner, 2026-11-18: "fees chart ka fees head add or delete se
     * assigned student ke fees structure automatic update hona chahiye") -
     * the catch-up for a head added or taken out before groups' students
     * followed their changes, and a nightly check after (fees:sync-groups):
     *
     *   - a head of the group a student lacks is billed to them;
     *   - a head no longer in the group comes off those who paid nothing on it.
     *
     * The same rules as spreadHeadChange(). With $write false nothing is
     * written and the counts are what it would do. Only the session given
     * (the current one when none is), and only while it is open.
     *
     * @return array{groups: int, added: int, removed: int, kept: int, refused: list<array{student: string, reason: string}>}
     */
    public function syncAllGroups(?AcademicSession $session = null, bool $write = true): array
    {
        $result = ['groups' => 0, 'added' => 0, 'removed' => 0, 'kept' => 0, 'refused' => []];
        $session ??= $this->context->session();

        if ($session === null || $session->isClosed()) {
            return $result;
        }

        $groups = FeeGroup::query()->where('is_active', true)->with('heads')->orderBy('id')->get();

        foreach ($groups as $group) {
            $touched = false;
            $inGroup = $group->heads->pluck('id')->map(fn ($id) => (int) $id)->all();

            // Heads its students are billed for through it, that it no longer has.
            $gone = DB::table('fee_assignments')
                ->join('fee_structure_lines', 'fee_structure_lines.fee_structure_version_id', '=', 'fee_assignments.fee_structure_version_id')
                ->where('fee_assignments.academic_session_id', $session->id)
                ->where('fee_assignments.fee_group_id', $group->id)
                ->where('fee_assignments.status', FeeAssignment::ACTIVE)
                ->whereNotIn('fee_structure_lines.fee_head_id', $inGroup ?: [0])
                ->distinct()
                ->pluck('fee_structure_lines.fee_head_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            foreach ($gone as $headId) {
                $done = $write
                    ? $this->spreadHeadChange($group, $headId, self::CHANGE_REMOVE, $session)
                    : $this->headChangeImpact($group, $headId, self::CHANGE_REMOVE, null, $session) + ['refused' => []];
                $result['removed'] += $done['changed'];
                $result['kept'] += $done['kept'];
                array_push($result['refused'], ...$done['refused']);
                $touched = $touched || $done['changed'] > 0;
            }

            if ($inGroup !== []) {
                if ($write) {
                    $done = $this->spreadHeadChange($group, 0, self::CHANGE_ADD, $session);
                    $result['added'] += $done['changed'];
                    array_push($result['refused'], ...$done['refused']);
                    $touched = $touched || $done['changed'] > 0;
                } else {
                    // A student counts once, however many heads they lack.
                    $lacking = [];
                    foreach ($inGroup as $headId) {
                        foreach ($this->studentsLacking($session, $group, $headId) as $studentId) {
                            $lacking[$studentId] = true;
                        }
                    }
                    $result['added'] += count($lacking);
                    $touched = $touched || $lacking !== [];
                }
            }

            $result['groups'] += $touched ? 1 : 0;
        }

        return $result;
    }

    /**
     * The students with the group who would be billed this head now: they
     * lack it, it applies to them, and they do not have it from elsewhere.
     *
     * @return list<int>
     */
    private function studentsLacking(AcademicSession $session, FeeGroup $group, int $headId): array
    {
        $head = FeeHead::query()->find($headId);
        $holders = $this->allGroupHolders($session, $group);

        if ($head === null || $holders === []) {
            return [];
        }

        $live = $this->liveAssignments($session, $holders);
        $lacking = [];

        foreach (Student::query()->whereIn('id', $holders)->get() as $student) {
            if ($this->holderOf($live->get((int) $student->id, collect()), $headId) === null
                && $head->appliesTo($this->ledger->isNewAdmission($student, $session), $student)) {
                $lacking[] = (int) $student->id;
            }
        }

        return $lacking;
    }

    /**
     * Every student with this group this session.
     *
     * @return list<int>
     */
    private function allGroupHolders(AcademicSession $session, FeeGroup $group): array
    {
        return FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->where('fee_group_id', $group->id)
            ->active()
            ->distinct()
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The group's live assignments this session that bill this head.
     *
     * @return Collection<int, FeeAssignment>
     */
    private function headAssignments(AcademicSession $session, FeeGroup $group, int $headId): Collection
    {
        return FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->where('fee_group_id', $group->id)
            ->active()
            ->whereHas('version.lines', fn ($q) => $q->where('fee_head_id', $headId))
            ->with(['version.lines', 'student', 'demands'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Whether a group assignment may be taken off and given again: it bills
     * this one head only, no money was taken on it, nothing was waived or let
     * off at the counter, and no line of it is split or carried.
     */
    private function canRedo(FeeAssignment $assignment): bool
    {
        if ($assignment->version->lines->count() !== 1 || $assignment->student === null) {
            return false;
        }

        $demandIds = $assignment->demands->pluck('id')->all();

        if ($assignment->demands->contains(fn (FeeDemand $d) => in_array($d->status, [FeeDemand::SPLIT, FeeDemand::CARRIED], true) || $d->split_from_id !== null)) {
            return false;
        }

        if ($demandIds === []) {
            return true;
        }

        return ! FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', $demandIds)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversedBy')
            ->where(fn ($q) => $q->whereIn('type', [FeeLedgerEntry::PAYMENT, FeeLedgerEntry::WAIVER])
                ->orWhere(fn ($q) => $q->where('type', FeeLedgerEntry::CONCESSION)->where('reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION)))
            ->exists();
    }

    // --------------------------------------------------------- class-wise

    /**
     * The classes a group is for, exactly these (owner, 2026-10-13). An empty
     * list unlinks it: it is then given by ticks only, as before. Nothing
     * already billed changes - this only says who the group is for from now.
     *
     * Refused, naming the class, the head and the other group, when a class
     * would then get the same head from two active groups.
     *
     * @param  list<int|string>  $classIds
     */
    public function setClasses(FeeGroup $group, array $classIds): void
    {
        $wanted = array_values(array_unique(array_filter(array_map('intval', $classIds), fn (int $id) => $id > 0)));

        DB::transaction(function () use ($group, $wanted) {
            // The group row is the lock: two desks linking classes take turns.
            FeeGroup::query()->whereKey($group->id)->lockForUpdate()->first();
            $group = $this->activeGroup((int) $group->id);

            $known = SchoolClass::query()->whereIn('id', $wanted)->pluck('id')->map(fn ($id) => (int) $id)->all();

            if (count($known) !== count($wanted)) {
                throw DomainRefusal::forField('classes', __('That class is not in this school. Reload the page and pick again.'));
            }

            // A group holding a Chosen-students head is given by ticks only.
            $chosen = $group->heads->first(fn (FeeHead $h) => $h->isForChosen());

            if ($wanted !== [] && $chosen !== null) {
                throw DomainRefusal::forField('classes', __(
                    '":group" has :chosen, which is given only to students picked by hand (Who pays: Assign to students), so this group cannot be given by class. Take :chosen out of the group first, then use Pick students under the class fee chart.',
                    [
                        'group' => $group->name,
                        'chosen' => $chosen->name,
                    ],
                ));
            }

            $this->refuseDoubleHeads($group, $wanted, $group->heads->map(fn (FeeHead $h) => (int) $h->id)->values()->all());

            $have = FeeGroupClass::query()->where('fee_group_id', $group->id)->pluck('school_class_id')->map(fn ($id) => (int) $id)->all();

            FeeGroupClass::query()
                ->where('fee_group_id', $group->id)
                ->whereNotIn('school_class_id', $wanted === [] ? [0] : $wanted)
                ->delete();

            foreach (array_diff($wanted, $have) as $classId) {
                try {
                    FeeGroupClass::create(['fee_group_id' => $group->id, 'school_class_id' => $classId]);
                } catch (UniqueConstraintViolationException) {
                    // Linked by another desk a moment ago - the same answer.
                }
            }
        });
    }

    /**
     * What "Give fees to students" would do, writing nothing - one
     * row per class-linked group and class (the given classes only, when given).
     *
     * `students` is the class's roll this session; `has_it` those who already
     * have the group; `to_give` those who would get at least one head of it.
     * `each_continuing` / `each_new` are what the group charges in a year to a
     * student on the roll before this session and to a new admission - the
     * full year, before any mid-year rule. `total` is what giving would bill:
     * the full year for a student on the roll from the start, and for a
     * student who joined mid-session (`mid_session` counts them among
     * `to_give`) their own bill under the school's mid-year setting
     * (FeeBillingRule). `skipped` names the students who
     * get a head less (or nothing) and why: a head they have from elsewhere.
     * A group not ready says why in `not_ready_reason` and gives nothing.
     *
     * $classes narrows it: one class id, a list of them (the classes ticked
     * on the chart; an empty list is no class at all), or null for every one.
     *
     * Fee charts per student: `chart_id` / `chart` are the chart the row's
     * group belongs to for the class, `charts` how many charts the class is
     * on. `students`, `has_it`, `to_give` and the totals count only the
     * class's students on that chart.
     *
     * @param  int|list<int>|null  $classes
     * @return array{
     *     rows: list<array{
     *         group_id: int, group: string, class_id: int, class: string, chart_id: int, chart: string, charts: int,
     *         ready: bool, not_ready_reason: ?string,
     *         students: int, has_it: int, to_give: int, new_admissions: int, mid_session: int,
     *         each_continuing: float, each_new: float, total: float,
     *         skipped: list<array{student: string, reason: string}>
     *     }>,
     *     to_give: int, mid_session: int, total: float, closed: bool
     * }
     */
    public function classPreview(AcademicSession $session, int|array|null $classes = null): array
    {
        $dated = $this->heads->datedPlanIds($session);
        $rows = [];
        $chartNames = FeeChart::query()->pluck('name', 'id');
        $classCharts = [];

        foreach ($this->classLinks($classes) as [$group, $class, $chartId]) {
            $reason = $this->classReason($group, $dated);
            $classCharts[(int) $class->id] ??= $this->charts->classChartIds((int) $class->id);
            $roll = $this->classRoll($session, (int) $class->id, $chartId);
            $ids = array_map('intval', $roll->keys()->all());
            $holders = $this->groupHolders($session, $group, $ids);
            $live = $this->liveAssignments($session, $ids);

            $row = [
                'group_id' => (int) $group->id,
                'group' => (string) $group->name,
                'class_id' => (int) $class->id,
                'class' => (string) $class->name,
                'chart_id' => $chartId,
                'chart' => (string) $chartNames->get($chartId, ''),
                'charts' => count($classCharts[(int) $class->id]),
                'ready' => $reason === null,
                'not_ready_reason' => $reason,
                'students' => $roll->count(),
                'has_it' => 0,
                'to_give' => 0,
                'new_admissions' => 0,
                'mid_session' => 0,
                'each_continuing' => $this->yearFor($group, false),
                'each_new' => $this->yearFor($group, true),
                'total' => 0.0,
                'skipped' => [],
            ];

            $total = 0.0;

            foreach ($roll as $studentId => $student) {
                if (isset($holders[$studentId])) {
                    $row['has_it']++;

                    continue;
                }

                $isNew = $this->ledger->isNewAdmission($student, $session);
                $given = 0.0;
                $heads = 0;
                $headIds = [];

                foreach ($group->heads as $head) {
                    $holder = $this->holderOf($live->get($studentId, collect()), (int) $head->id);

                    if ($holder !== null) {
                        $row['skipped'][] = ['student' => $student->fullName(), 'reason' => $this->heldElsewhere($head, $holder)];

                        continue;
                    }

                    if (! $head->appliesTo($isNew, $student)) {
                        continue;
                    }

                    $given += (float) $head->pivot->amount;
                    $heads++;
                    $headIds[] = (int) $head->id;
                }

                if ($heads > 0 && $reason === null) {
                    $row['to_give']++;
                    $row['new_admissions'] += $isNew ? 1 : 0;

                    // A mid-session joiner is billed by the school's
                    // mid-year setting, so their share is worked out as
                    // their bill will be - not the full year.
                    if ($this->joinedMidSession($student, $session)) {
                        $row['mid_session']++;
                        $given = $this->billFor($session, $group, $student, $headIds);
                    }

                    $total += $given;
                }
            }

            $row['total'] = Money::paise($total);
            $rows[] = $row;
        }

        return [
            'rows' => $rows,
            'to_give' => array_sum(array_column($rows, 'to_give')),
            'mid_session' => array_sum(array_column($rows, 'mid_session')),
            'total' => Money::paise(array_sum(array_column($rows, 'total'))),
            'closed' => $session->isClosed(),
        ];
    }

    /**
     * Give each class-linked group to every student of its classes (the given
     * classes only, when given) who does not have it yet - "Give fees to
     * students". Only adds: nobody's fees are taken off or changed, and a
     * second run changes nothing.
     *
     * Each student goes through the same path as a tick on Assign to
     * students (syncGroup), so a head they have from elsewhere is skipped and
     * reported, the head's "who pays" and the mid-year rule are applied by
     * billing (FeeLedgerService::planDemands), and one refusal does not stop
     * the rest. A group not ready is passed over and named. $classes narrows
     * it as on classPreview(); `classes` counts the classes in which somebody
     * got fees.
     *
     * @param  int|list<int>|null  $classes
     * @return array{added: int, groups: int, classes: int, refused: list<array{student: string, reason: string}>, not_ready: list<string>}
     */
    public function assignClasses(AcademicSession $session, int|array|null $classes = null): array
    {
        $this->assignments->refuseIfClosed($session);

        $dated = $this->heads->datedPlanIds($session);
        $result = ['added' => 0, 'groups' => 0, 'classes' => 0, 'refused' => [], 'not_ready' => []];
        $gaveIn = [];

        foreach ($this->classLinks($classes) as [$group, $class, $chartId]) {
            $reason = $this->classReason($group, $dated);

            if ($reason !== null) {
                $result['not_ready'][] = __(':group (:class): :reason', ['group' => $group->name, 'class' => $class->name, 'reason' => $this->lowerFirst($reason)]);

                continue;
            }

            // Only the class's students on the group's chart.
            $roll = array_map('intval', $this->classRoll($session, (int) $class->id, $chartId)->keys()->all());

            if ($roll === []) {
                continue;
            }

            // Those who have the group get any fee added to it since (owner, 2026-11-18).
            $done = $this->syncGroup($session, (int) $group->id, $roll, $roll);

            $result['added'] += $done['added'];
            $result['groups'] += $done['added'] > 0 ? 1 : 0;
            if ($done['added'] > 0) {
                $gaveIn[(int) $class->id] = true;
            }
            array_push($result['refused'], ...$this->realRefusals($group, $done['refused']));
        }

        $result['classes'] = count($gaveIn);

        return $result;
    }

    /**
     * One class's students with one of its class-linked groups - the list a
     * row of "Give fees to students" opens (owner, 2026-10-14). Writes
     * nothing.
     *
     * Each row is groupRoster()'s, plus: `joined_mid_session` (admitted after
     * the session began), `is_new` (a new admission for this session),
     * `can_give` (does not have the group, and at least one head of it would
     * bill them), `will_pay` (what giving would bill them - a mid-session
     * joiner's own bill under the school's mid-year setting, otherwise the
     * year), `held_elsewhere` (a head they have from somewhere else, so it is
     * left out for them) and `nothing_reason` (why a student without the
     * group gets nothing from it).
     *
     * Only the class's students on the group's fee chart are listed, and
     * each row carries `chart_id` (that chart).
     *
     * Refused when the group is not linked to the class.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function classStudents(AcademicSession $session, int $groupId, int $classId, ?int $sectionId = null, string $search = ''): Collection
    {
        $group = $this->linkedGroup($groupId, $classId);
        $chartId = $this->charts->groupChartId($group, $classId);
        $classCharts = $this->charts->classChartIds($classId);

        $rows = $this->groupRoster($session, $groupId, $classId, $sectionId, null, null, $search)
            ->filter(fn (array $r) => $this->charts->studentChartId($classId, $this->enrollmentChart($r['enrollment']), $classCharts) === $chartId)
            ->map(fn (array $r) => $r + ['chart_id' => $chartId])
            ->values();

        $without = $rows->reject(fn (array $r) => $r['has'])->map(fn (array $r) => (int) $r['student']->id)->values()->all();
        $live = $this->liveAssignments($session, $without);

        return $rows->map(function (array $row) use ($session, $group, $live) {
            /** @var Student $student */
            $student = $row['student'];
            $isNew = $this->ledger->isNewAdmission($student, $session);

            $row += [
                'joined_mid_session' => $this->joinedMidSession($student, $session),
                'is_new' => $isNew,
                'can_give' => false,
                'will_pay' => null,
                'held_elsewhere' => [],
                'nothing_reason' => null,
            ];

            if ($row['has']) {
                return $row;
            }

            $headIds = [];

            foreach ($group->heads as $head) {
                $holder = $this->holderOf($live->get((int) $student->id, collect()), (int) $head->id);

                if ($holder !== null) {
                    $row['held_elsewhere'][] = $this->heldElsewhere($head, $holder);

                    continue;
                }

                if ($head->appliesTo($isNew, $student)) {
                    $headIds[] = (int) $head->id;
                }
            }

            if ($headIds === []) {
                $row['nothing_reason'] = $row['held_elsewhere'] !== []
                    ? implode(' ', $row['held_elsewhere'])
                    : $this->nothingForThem($group, $isNew);

                return $row;
            }

            $row['can_give'] = true;
            $row['will_pay'] = $row['joined_mid_session']
                ? $this->billFor($session, $group, $student, $headIds)
                : Money::paise((float) $group->heads
                    ->filter(fn (FeeHead $h) => in_array((int) $h->id, $headIds, true))
                    ->sum(fn (FeeHead $h) => (float) $h->pivot->amount));

            return $row;
        });
    }

    /**
     * Give one class-linked group to these students only - the ticks on a
     * class's list on "Give fees to students" (owner, 2026-10-14), for a
     * student who joined mid-session or one left out before. Only adds: a
     * student who already has the group gets only a fee added to it since
     * (owner, 2026-11-18), else is counted as `unchanged`; nobody's fees are
     * taken off. Each student goes
     * through syncGroup, the one path every group is given by, so the mid-year
     * setting and each head's "who pays" apply in billing as always.
     *
     * With a class, the group must be linked to it and every student must be
     * on its roll this session; a student who is not is refused by name - so
     * is a student of the class on another of its fee charts.
     *
     * @param  list<int|string>  $studentIds
     * @return array{added: int, unchanged: int, refused: list<array{student: string, reason: string}>}
     */
    public function giveToStudents(AcademicSession $session, FeeGroup|int $group, array $studentIds, ?int $classId = null): array
    {
        $this->assignments->refuseIfClosed($session);

        $groupId = $group instanceof FeeGroup ? (int) $group->id : $group;
        $group = $classId === null ? $this->activeGroup($groupId) : $this->linkedGroup($groupId, $classId);

        $reason = $this->classReason($group, $this->heads->datedPlanIds($session));

        if ($reason !== null) {
            throw DomainRefusal::forField('group', __(':group cannot be given yet: :reason.', ['group' => $group->name, 'reason' => $this->lowerFirst($reason)]));
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds), fn (int $id) => $id > 0)));
        $result = ['added' => 0, 'unchanged' => 0, 'refused' => []];

        if ($ids === []) {
            return $result;
        }

        if ($classId !== null) {
            $inClass = array_map('intval', $this->classRoll($session, $classId)->keys()->all());
            $outside = array_values(array_diff($ids, $inClass));

            if ($outside !== []) {
                $class = (string) SchoolClass::query()->whereKey($classId)->value('name');

                foreach (Student::whereIn('id', $outside)->get() as $student) {
                    $result['refused'][] = ['student' => $student->fullName(), 'reason' => __('Not in :class this session.', ['class' => $class])];
                }

                $ids = array_values(array_intersect($ids, $inClass));
            }

            // In the class, but following another of its fee charts.
            $chartId = $this->charts->groupChartId($group, $classId);
            $onChart = array_map('intval', $this->classRoll($session, $classId, $chartId)->keys()->all());
            $otherChart = array_values(array_diff($ids, $onChart));

            if ($otherChart !== []) {
                $classCharts = $this->charts->classChartIds($classId);
                $names = FeeChart::query()->pluck('name', 'id');
                $enrolled = Enrollment::query()
                    ->where('academic_session_id', $session->id)
                    ->where('school_class_id', $classId)
                    ->where('status', 'ACTIVE')
                    ->whereIn('student_id', $otherChart)
                    ->with('student')
                    ->get();

                foreach ($enrolled as $enrollment) {
                    if ($enrollment->student === null) {
                        continue;
                    }

                    $theirs = $this->charts->studentChartId($classId, $this->enrollmentChart($enrollment), $classCharts);
                    $result['refused'][] = [
                        'student' => $enrollment->student->fullName(),
                        'reason' => __('On the ":chart" fee chart, not this one.', ['chart' => $names->get($theirs, '?')]),
                    ];
                }

                $ids = array_values(array_intersect($ids, $onChart));
            }
        }

        // Students who have the group go through too: a fee added to the
        // group since they got it is given to them now (owner, 2026-11-18);
        // otherwise they come back `unchanged`.
        $done = $this->syncGroup($session, (int) $group->id, $ids, $ids);

        $result['added'] = $done['added'];
        $result['unchanged'] += $done['unchanged'];
        array_push($result['refused'], ...$this->realRefusals($group, $done['refused']));

        return $result;
    }

    /**
     * Take one class-linked group off these students only - the ticks on a
     * class's list on "Give fees to students" (owner, 2026-11-01: "student
     * wise checkbox for assign and unassign"). Each student goes through
     * syncGroup's untick path: unpaid bill lines are reversed, never deleted,
     * and a student on whom money was taken on the group is refused by name.
     * A student without the group is `unchanged`.
     *
     * The group must be linked to the class, and every student on its roll
     * this session; a student who is not is refused by name.
     *
     * @param  list<int|string>  $studentIds
     * @return array{removed: int, unchanged: int, refused: list<array{student: string, reason: string}>}
     */
    public function takeFromStudents(AcademicSession $session, int $groupId, array $studentIds, int $classId): array
    {
        $this->assignments->refuseIfClosed($session);

        $group = $this->linkedGroup($groupId, $classId);
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds), fn (int $id) => $id > 0)));
        $result = ['removed' => 0, 'unchanged' => 0, 'refused' => []];

        if ($ids === []) {
            return $result;
        }

        $inClass = array_map('intval', $this->classRoll($session, $classId)->keys()->all());
        $outside = array_values(array_diff($ids, $inClass));

        if ($outside !== []) {
            $class = (string) SchoolClass::query()->whereKey($classId)->value('name');

            foreach (Student::whereIn('id', $outside)->get() as $student) {
                $result['refused'][] = ['student' => $student->fullName(), 'reason' => __('Not in :class this session.', ['class' => $class])];
            }

            $ids = array_values(array_intersect($ids, $inClass));
        }

        $holders = $this->groupHolders($session, $group, $ids);
        $with = array_values(array_filter($ids, fn (int $id) => isset($holders[$id])));
        $result['unchanged'] = count($ids) - count($with);

        if ($with === []) {
            return $result;
        }

        $done = $this->syncGroup($session, (int) $group->id, $with, []);

        $result['removed'] = $done['removed'];
        $result['unchanged'] += $done['unchanged'];
        array_push($result['refused'], ...$done['refused']);

        return $result;
    }

    /**
     * A refusal list without the heads that are simply not for the student -
     * an admission fee passing over forty continuing students is the rule
     * working, not forty things to read.
     *
     * @param  list<array{student: string, reason: string}>  $refused
     * @return list<array{student: string, reason: string}>
     */
    private function realRefusals(FeeGroup $group, array $refused): array
    {
        $notForThem = $group->heads
            ->filter(fn (FeeHead $h) => ($h->applies_to ?? FeeHead::FOR_EVERYONE) !== FeeHead::FOR_EVERYONE || $h->board_id !== null)
            ->map(fn (FeeHead $h) => $this->heads->nothingToBill($h))
            ->all();

        return array_values(array_filter($refused, fn (array $r) => ! in_array($r['reason'], $notForThem, true)));
    }

    /**
     * A student just admitted into a class, or moved into one, gets the
     * groups linked to it - inside the caller's transaction, through the same
     * path as a tick. A class with no linked group, a group not ready, a
     * closed session: nothing happens, and the admission still goes through.
     * Nothing is taken off a student who moved out of a class.
     *
     * @return array{added: int, refused: list<array{student: string, reason: string}>}
     */
    public function giveClassGroups(Student $student, AcademicSession $session): array
    {
        $result = ['added' => 0, 'refused' => []];

        if ($session->isClosed()) {
            return $result;
        }

        $enrollment = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('student_id', $student->id)
            ->where('status', 'ACTIVE')
            ->first(['id', 'school_class_id', 'fee_chart_id']);

        if ($enrollment === null || $enrollment->school_class_id === null) {
            return $result;
        }

        $classId = (int) $enrollment->school_class_id;
        $dated = null;
        $theirs = null;

        foreach ($this->classLinks($classId) as [$group, , $chartId]) {
            // Only the groups of the chart the student follows - a new
            // admission follows the class's main chart.
            $theirs ??= $this->charts->studentChartId($classId, $this->enrollmentChart($enrollment));

            if ($chartId !== $theirs) {
                continue;
            }

            $dated ??= $this->heads->datedPlanIds($session);

            if ($this->classReason($group, $dated) !== null || $this->groupHolders($session, $group, [(int) $student->id]) !== []) {
                continue;
            }

            $done = $this->syncGroup($session, (int) $group->id, [(int) $student->id], [(int) $student->id]);
            $result['added'] += $done['added'];
            array_push($result['refused'], ...$this->realRefusals($group, $done['refused']));
        }

        return $result;
    }

    /**
     * Move students of a class to another of its fee charts (owner,
     * 2026-11-01: "kuch student ko dusre type ka fees chart assign kar pau").
     *
     * Refused whole when the session is closed or the chart is not one of the
     * class's charts. Then each student on their own - one transaction, the
     * student row locked, so one refusal does not undo the others:
     *
     *   - already on that chart: `unchanged`;
     *   - otherwise every fee they have through the old chart's groups for the
     *     class comes off (the untick path of Assign to students - unpaid bill
     *     lines reversed, never deleted). Refused for the student once any
     *     money was taken on them: the receipt names those fees;
     *   - the enrollment then follows the new chart (NULL for the main one);
     *   - and only when they had fees through the old chart, the new chart's
     *     ready groups are given (the tick path), so a student nobody had
     *     given fees yet is simply moved. `given` counts students who got
     *     new fees.
     *
     * @param  list<int|string>  $studentIds
     * @return array{moved: int, unchanged: int, given: int, refused: list<array{student: string, reason: string}>}
     */
    public function changeStudentChart(AcademicSession $session, int $classId, array $studentIds, int $chartId): array
    {
        $this->assignments->refuseIfClosed($session);

        $class = SchoolClass::query()->find($classId);

        if ($class === null) {
            throw DomainRefusal::forField('chart', __('That class is not in this school. Reload the page.'));
        }

        $classCharts = $this->charts->classChartIds($classId);

        if (! in_array($chartId, $classCharts, true)) {
            throw DomainRefusal::forField('chart', __('That fee chart is not one of :class\'s fee charts. Reload the page and choose again.', ['class' => $class->name]));
        }

        $chart = FeeChart::query()->find($chartId);

        if ($chart === null) {
            throw DomainRefusal::forField('chart', __('That fee chart is no longer there. Reload the page.'));
        }

        $mainId = $classCharts[0];
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds), fn (int $id) => $id > 0)));
        $result = ['moved' => 0, 'unchanged' => 0, 'given' => 0, 'refused' => []];

        if ($ids === []) {
            return $result;
        }

        $links = $this->classLinks($classId);
        $dated = $this->heads->datedPlanIds($session);
        $postedOn = $this->assignments->asAt($session)->toDateString();
        $by = trim((string) auth()->user()?->name);
        $reason = sprintf('Moved to the fee chart "%s" by %s', $chart->name, $by !== '' ? $by : 'the system');
        $students = Student::whereIn('id', $ids)->orderBy('first_name')->orderBy('last_name')->get();
        $movedNames = [];

        foreach ($students as $student) {
            try {
                $outcome = DB::transaction(function () use ($session, $student, $classId, $class, $chartId, $mainId, $links, $dated, $postedOn, $reason, &$result) {
                    Student::query()->whereKey($student->id)->lockForUpdate()->first();

                    $enrollment = Enrollment::query()
                        ->where('academic_session_id', $session->id)
                        ->where('student_id', $student->id)
                        ->where('school_class_id', $classId)
                        ->where('status', 'ACTIVE')
                        ->lockForUpdate()
                        ->first();

                    if ($enrollment === null) {
                        throw new DomainRefusal(__('Not in :class this session.', ['class' => $class->name]));
                    }

                    $classCharts = $this->charts->classChartIds($classId);
                    $old = $this->charts->studentChartId($classId, $this->enrollmentChart($enrollment), $classCharts);

                    if ($old === $chartId) {
                        return 'unchanged';
                    }

                    // Every fee through the old chart's groups for the class.
                    $oldGroups = array_values(array_filter($links, fn (array $l) => $l[2] === $old));
                    $mine = FeeAssignment::query()
                        ->where('academic_session_id', $session->id)
                        ->where('student_id', $student->id)
                        ->whereIn('fee_group_id', array_map(fn (array $l) => (int) $l[0]->id, $oldGroups) ?: [0])
                        ->active()
                        ->with('group')
                        ->get();

                    // The receipt names these fees: once paid, they stay.
                    $paid = $mine->first(fn (FeeAssignment $a) => FeeLedgerEntry::query()
                        ->whereIn('fee_demand_id', FeeDemand::query()->where('fee_assignment_id', $a->id)->select('id'))
                        ->ofType(FeeLedgerEntry::PAYMENT)
                        ->exists());

                    if ($paid !== null) {
                        throw new DomainRefusal(__(
                            'Money has already been taken on :group, so the fee chart cannot change. See Collect fees.',
                            [
                                'group' => $paid->group?->name ?? __('these fees'),
                            ],
                        ));
                    }

                    $hadFees = $mine->isNotEmpty();

                    foreach ($oldGroups as [$group]) {
                        $this->syncOne($session, $student, (int) $enrollment->id, $group, [], false, $postedOn, $reason);
                    }

                    $enrollment->forceFill(['fee_chart_id' => $chartId === $mainId ? null : $chartId])->save();

                    $gotNew = false;

                    if ($hadFees) {
                        foreach ($links as [$group, , $groupChart]) {
                            if ($groupChart !== $chartId || $this->classReason($group, $dated) !== null) {
                                continue;
                            }

                            [$done, $refused] = $this->syncOne(
                                $session, $student, (int) $enrollment->id, $group,
                                $this->linesOf($session, $group), true, $postedOn, $reason,
                            );

                            $gotNew = $gotNew || $done === 'added';
                            array_push($result['refused'], ...$this->realRefusals($group, $refused));
                        }
                    }

                    return $gotNew ? 'given' : 'moved';
                });
            } catch (DomainRefusal $refusal) {
                $result['refused'][] = ['student' => $student->fullName(), 'reason' => $refusal->getMessage()];

                continue;
            } catch (UniqueConstraintViolationException) {
                $result['refused'][] = ['student' => $student->fullName(), 'reason' => __('Somebody else was changing fees for this student at the same moment. Check and try again.')];

                continue;
            }

            if ($outcome === 'unchanged') {
                $result['unchanged']++;

                continue;
            }

            $result['moved']++;
            $result['given'] += $outcome === 'given' ? 1 : 0;
            $movedNames[] = $student->fullName();
        }

        if ($movedNames !== []) {
            $this->activity->log('fee.student_chart_changed', sprintf(
                'Moved %d student(s) of %s to the fee chart "%s": %s',
                count($movedNames),
                $class->name,
                $chart->name,
                implode(', ', $movedNames),
            ), $chart);
        }

        return $result;
    }

    // -------------------------------------------------------------- internal

    /**
     * Why a class-linked group is not given by class now, or null. Besides
     * not being ready, a group holding a Chosen-students head is passed
     * over whole - setGroupHead and setClasses refuse that pairing, so this
     * only guards rows written before the rule.
     *
     * @param  list<int>  $datedPlanIds
     */
    private function classReason(FeeGroup $group, array $datedPlanIds): ?string
    {
        $chosen = $group->heads->first(fn (FeeHead $h) => $h->isForChosen());

        if ($chosen !== null) {
            return __(':head is given only to students picked by hand. Take it out of this group', ['head' => $chosen->name]);
        }

        return $this->notReadyReason($group, $datedPlanIds);
    }

    /**
     * Refuse when a class would get one of these heads from this group and
     * from another active group too - of the same fee chart for that class.
     * Two charts of one class each carry their own Tuition fee: a student
     * follows one chart, so never gets both.
     *
     * @param  list<int>  $classIds
     * @param  list<int>  $headIds
     */
    private function refuseDoubleHeads(FeeGroup $group, array $classIds, array $headIds): void
    {
        if ($classIds === [] || $headIds === []) {
            return;
        }

        $mains = $this->charts->mainChartIds($classIds);

        $others = FeeGroup::query()
            ->active()
            ->whereKeyNot($group->id)
            ->whereHas('classes', fn ($q) => $q->whereIn('school_classes.id', $classIds))
            ->whereHas('heads', fn ($q) => $q->whereIn('fee_heads.id', $headIds))
            ->with(['classes', 'heads'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        foreach ($others as $other) {
            $class = $other->classes->first(fn (SchoolClass $c) => in_array((int) $c->id, $classIds, true)
                && $this->charts->groupChartId($other, (int) $c->id, $mains) === $this->charts->groupChartId($group, (int) $c->id, $mains));
            $head = $other->heads->first(fn (FeeHead $h) => in_array((int) $h->id, $headIds, true));

            if ($class !== null && $head !== null) {
                throw DomainRefusal::forField('classes', __(
                    ':class already gets :head from ":other". Take :class out of that group first, or take :head out of one of the two groups.',
                    [
                        'class' => $class->name,
                        'head' => $head->name,
                        'other' => $other->name,
                    ],
                ));
            }
        }
    }

    /**
     * Every (group, class) link of the school's active groups, in group then
     * class order - only the given class or classes when given (an empty
     * list gives no link at all). Each with the chart the group belongs to
     * for that class (chart(G, C)).
     *
     * @param  int|list<int>|null  $classes
     * @return list<array{0: FeeGroup, 1: SchoolClass, 2: int}>
     */
    private function classLinks(int|array|null $classes): array
    {
        $only = $classes === null ? null : array_values(array_unique(array_map('intval', (array) $classes)));

        if ($only === []) {
            return [];
        }

        $groups = FeeGroup::query()
            ->active()
            ->whereHas('classes', fn ($q) => $only === null ? $q : $q->whereIn('school_classes.id', $only))
            ->with(['heads' => fn ($q) => $q->with('plan'), 'classes'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $links = [];
        $mains = $this->charts->mainChartIds(
            $groups->flatMap(fn (FeeGroup $g) => $g->classes->pluck('id'))->map(fn ($id) => (int) $id)->unique()->values()->all(),
        );

        foreach ($groups as $group) {
            $classes = $group->classes
                ->filter(fn (SchoolClass $c) => $only === null || in_array((int) $c->id, $only, true))
                ->sortBy(fn (SchoolClass $c) => [(int) $c->sequence, (string) $c->code]);

            foreach ($classes as $class) {
                $links[] = [$group, $class, $this->charts->groupChartId($group, (int) $class->id, $mains)];
            }
        }

        return $links;
    }

    /**
     * A class's roll this session, keyed by student id - given a chart, only
     * the students following it (chart(S)).
     *
     * @return Collection<int, Student>
     */
    private function classRoll(AcademicSession $session, int $classId, ?int $chartId = null): Collection
    {
        $classCharts = $chartId === null ? [] : $this->charts->classChartIds($classId);

        return Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('school_class_id', $classId)
            ->where('status', 'ACTIVE')
            ->with('student')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->filter(fn (Enrollment $e) => $chartId === null
                || $this->charts->studentChartId($classId, $this->enrollmentChart($e), $classCharts) === $chartId)
            ->mapWithKeys(fn (Enrollment $e) => [(int) $e->student_id => $e->student]);
    }

    /** The chart stored on an enrollment, or null for the class's main chart. */
    private function enrollmentChart(Enrollment $enrollment): ?int
    {
        return $enrollment->fee_chart_id === null ? null : (int) $enrollment->fee_chart_id;
    }

    /**
     * Each head of the group with its amount and the plan it bills on this
     * session - what syncOne gives.
     *
     * @return list<array{head: FeeHead, amount: float, plan: FeePlan}>
     */
    private function linesOf(AcademicSession $session, FeeGroup $group): array
    {
        return $group->heads
            ->map(fn (FeeHead $head) => [
                'head' => $head,
                'amount' => Money::paise((float) $head->pivot->amount),
                'plan' => $this->heads->resolvePlan($session, (int) $head->fee_plan_id),
            ])
            ->values()
            ->all();
    }

    /**
     * Which of these students have this group this session.
     *
     * @param  list<int>  $studentIds
     * @return array<int, true>
     */
    private function groupHolders(AcademicSession $session, FeeGroup $group, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->where('fee_group_id', $group->id)
            ->whereIn('student_id', $studentIds)
            ->active()
            ->pluck('student_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /**
     * These students' active assignments this session, with their lines.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, Collection<int, FeeAssignment>>
     */
    private function liveAssignments(AcademicSession $session, array $studentIds): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        return FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $studentIds)
            ->active()
            ->with(['version.structure', 'version.lines', 'group'])
            ->orderBy('id')
            ->get()
            ->groupBy(fn (FeeAssignment $a) => (int) $a->student_id);
    }

    /**
     * The assignment that already charges this head, if any - the same test
     * syncOne makes.
     *
     * @param  Collection<int, FeeAssignment>  $live
     */
    private function holderOf(Collection $live, int $headId): ?FeeAssignment
    {
        return $live->first(fn (FeeAssignment $a) => $a->version->lines
            ->contains(fn (FeeStructureLine $l) => (int) $l->fee_head_id === $headId && (float) $l->amount > 0));
    }

    /**
     * Why a student without the group gets nothing from it, in words the
     * clerk can act on (owner, 2026-11-01: a student unassigned could not be
     * given the fees again - the group held only the admission fee, its
     * tuition head having been retired). Names what the group holds now.
     */
    private function nothingForThem(FeeGroup $group, bool $isNew): string
    {
        $priced = $group->heads->filter(fn (FeeHead $h) => (float) $h->pivot->amount > 0);

        if ($priced->isEmpty()) {
            return __('This class has no fees on the fee chart yet. Type them on Fee setup first.');
        }

        $only = $priced->map(fn (FeeHead $h) => $h->whoPaysLabel() !== null
            ? sprintf('%s (%s)', $h->name, $h->whoPaysLabel())
            : (string) $h->name)->implode(', ');

        return __(
            'On the fee chart this class now has only :heads, which is not for this :who. Type the class\'s other fees (like tuition) on Fee setup, then give them here.',
            [
                'heads' => $only,
                'who' => $isNew ? __('new admission') : __('student'),
            ],
        );
    }

    /** Admitted after this session began - billed by the school's mid-year setting. */
    private function joinedMidSession(Student $student, AcademicSession $session): bool
    {
        return $student->admission_date !== null
            && $student->admission_date->gt($session->starts_on)
            && $student->admission_date->lte($session->ends_on);
    }

    /**
     * What these heads of the group would bill this student this session -
     * worked out by FeeLedgerService::planDemands, as their bill will be
     * (the mid-year setting, a once-a-year head moved to the joining
     * instalment). A head whose plan cannot be read counts its full amount.
     *
     * @param  list<int>  $headIds
     */
    private function billFor(AcademicSession $session, FeeGroup $group, Student $student, array $headIds): float
    {
        $total = 0.0;

        foreach ($group->heads as $head) {
            if (! in_array((int) $head->id, $headIds, true)) {
                continue;
            }

            try {
                $total += $this->heads->preview($session, [(int) $head->id => (float) $head->pivot->amount], (int) $head->fee_plan_id, $student)['annual'];
            } catch (DomainRefusal) {
                $total += (float) $head->pivot->amount;
            }
        }

        return Money::paise($total);
    }

    /** An active group linked to this class - or a refusal on `group`. */
    private function linkedGroup(int $groupId, int $classId): FeeGroup
    {
        $group = $this->activeGroup($groupId);

        $linked = FeeGroupClass::query()
            ->where('fee_group_id', $group->id)
            ->where('school_class_id', $classId)
            ->exists();

        if (! $linked) {
            throw DomainRefusal::forField('group', __('That fee group is not given to this class. Reload the page.'));
        }

        return $group;
    }

    /** What the group charges in a year to a new admission, or to a student here before. */
    private function yearFor(FeeGroup $group, bool $isNew): float
    {
        return Money::paise((float) $group->heads
            ->filter(fn (FeeHead $h) => $h->appliesTo($isNew))
            ->sum(fn (FeeHead $h) => (float) $h->pivot->amount));
    }

    /**
     * The classes a group is for, in class order.
     *
     * @return list<array{id: int, name: string}>
     */
    private function classRows(FeeGroup $group): array
    {
        return $group->classes
            ->sortBy(fn (SchoolClass $c) => [(int) $c->sequence, (string) $c->code])
            ->map(fn (SchoolClass $c) => ['id' => (int) $c->id, 'name' => (string) $c->name])
            ->values()
            ->all();
    }

    /**
     * One student's side of a sync, inside the caller's transaction.
     *
     * @param  list<array{head: FeeHead, amount: float, plan: FeePlan}>  $lines
     * @return array{0: 'added'|'removed'|'unchanged'|null, 1: list<array{student: string, reason: string}>}
     */
    private function syncOne(
        AcademicSession $session,
        Student $student,
        int $enrollmentId,
        FeeGroup $group,
        array $lines,
        bool $ticked,
        string $postedOn,
        string $reason,
    ): array {
        // The student row is the lock: two desks syncing this child at the
        // same moment take turns, so "has it" is read after the other wrote.
        Student::query()->whereKey($student->id)->lockForUpdate()->first();

        $live = FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->where('student_id', $student->id)
            ->active()
            ->with(['version.structure', 'version.lines', 'group'])
            ->orderBy('id')
            ->get();

        $mine = $live->filter(fn (FeeAssignment $a) => (int) $a->fee_group_id === (int) $group->id);
        $name = $student->fullName();

        if (! $ticked) {
            if ($mine->isEmpty()) {
                return ['unchanged', []];
            }

            $paidOn = FeeLedgerEntry::query()
                ->whereIn('fee_demand_id', FeeDemand::query()->whereIn('fee_assignment_id', $mine->pluck('id'))->select('id'))
                ->ofType(FeeLedgerEntry::PAYMENT)
                ->exists();

            if ($paidOn) {
                throw new DomainRefusal(__('Money has already been taken on :group, so it cannot be taken off here.', ['group' => $group->name]));
            }

            foreach ($mine as $assignment) {
                $this->ledger->cancelAssignment($assignment, $reason);
            }

            return ['removed', []];
        }

        $hadIt = $mine->isNotEmpty();
        $given = 0;
        $refused = [];

        foreach ($lines as $line) {
            $head = $line['head'];
            $holder = $live->first(fn (FeeAssignment $a) => $a->version->lines
                ->contains(fn (FeeStructureLine $l) => (int) $l->fee_head_id === (int) $head->id && (float) $l->amount > 0));

            if ($holder !== null) {
                if (! $hadIt && (int) $holder->fee_group_id !== (int) $group->id) {
                    $refused[] = ['student' => $name, 'reason' => $this->heldElsewhere($head, $holder)];
                }

                continue;
            }

            $version = $this->heads->versionFor($session, $student, $head, $line['amount'], $line['plan']);

            if ($this->ledger->planDemands($version, $student, $session) === []) {
                if (! $hadIt) {
                    $refused[] = ['student' => $name, 'reason' => $this->heads->nothingToBill($head)];
                }

                continue;
            }

            $assignment = $this->ledger->assign($student, $version, FeeAssignment::MANUAL, null, $enrollmentId);
            $assignment->update(['fee_group_id' => $group->id]);
            $this->ledger->raiseDemands($assignment, $postedOn);

            $given++;
        }

        return match (true) {
            $given > 0 => ['added', $refused],
            $hadIt => ['unchanged', []],
            // Every head refused: the student is reported, not counted.
            default => [null, $refused],
        };
    }

    /** Where a head the student already has came from, as a sentence. */
    private function heldElsewhere(FeeHead $head, FeeAssignment $holder): string
    {
        $structure = $holder->version->structure;

        return match (true) {
            $holder->fee_group_id !== null => __('Already has :head from :group.', ['head' => $head->name, 'group' => $holder->group?->name ?? __('another fee group')]),
            $structure->isHeadWise() => __('Already has :head at :amount, given on its own.', ['head' => $head->name, 'amount' => $this->rupees((float) $holder->version->lines->sum('amount'))]),
            default => __('Already charged :head on the price list ":structure".', ['head' => $head->name, 'structure' => $structure->name]),
        };
    }

    /**
     * Who among these students has this group this session.
     *
     * `amount` is what its assignments billed them (bills not cancelled),
     * `paid` the money received on them and not handed back, and
     * `money_taken` whether any payment was ever posted - even one later
     * reversed, which FeeLedgerService::cancelAssignment refuses on too.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, array{assignment_ids: list<int>, head_ids: list<int>, amount: float, paid: float, money_taken: bool}>
     */
    private function holdings(AcademicSession $session, FeeGroup $group, array $studentIds): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        $assignments = FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->where('fee_group_id', $group->id)
            ->whereIn('student_id', $studentIds)
            ->active()
            ->with('version.lines')
            ->orderBy('id')
            ->get();

        if ($assignments->isEmpty()) {
            return collect();
        }

        $demands = FeeDemand::query()
            ->whereIn('fee_assignment_id', $assignments->pluck('id'))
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
                /** @var Collection<int, FeeDemand> $own */
                $own = $mine->flatMap(fn (FeeAssignment $a) => $demands->get($a->id, collect()));
                $entries = $own->flatMap(fn (FeeDemand $d) => $payments->get($d->id, collect()));

                return [(int) $studentId => [
                    'assignment_ids' => $mine->map(fn (FeeAssignment $a) => (int) $a->id)->values()->all(),
                    'head_ids' => $mine
                        ->flatMap(fn (FeeAssignment $a) => $a->version->lines->pluck('fee_head_id'))
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->values()
                        ->all(),
                    'amount' => Money::paise((float) $own->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount')),
                    'paid' => Money::paise(abs((float) $entries->reject(fn (FeeLedgerEntry $e) => (bool) $e->getAttribute('reversed_by_exists'))->sum('amount'))),
                    'money_taken' => $entries->isNotEmpty(),
                ]];
            });
    }

    /**
     * The group's heads as the screens show them, in the group's order.
     *
     * @return list<array{head_id: int, head: string, amount: float, plan: ?string, charge_once: bool}>
     */
    private function headRows(FeeGroup $group): array
    {
        return $group->heads
            ->map(fn (FeeHead $head) => [
                'head_id' => (int) $head->id,
                'head' => (string) $head->name,
                'amount' => Money::paise((float) $head->pivot->amount),
                'plan' => $this->heads->planOf($head)?->name,
                'charge_once' => (bool) $head->charge_once,
            ])
            ->values()
            ->all();
    }

    /**
     * Why this group cannot be given to students yet, or null when it can.
     *
     * @param  list<int>  $datedPlanIds  plans with every instalment dated this session
     */
    private function notReadyReason(FeeGroup $group, array $datedPlanIds): ?string
    {
        if ($group->heads->isEmpty()) {
            return __('No heads in this group yet');
        }

        foreach ($group->heads as $head) {
            if (! $head->is_active) {
                return __(':head is no longer in use', ['head' => $head->name]);
            }

            if ((float) $head->pivot->amount <= 0) {
                return __(':head has no amount in this group', ['head' => $head->name]);
            }

            $plan = $this->heads->planOf($head);

            if ($plan === null) {
                return __(':head has no due dates', ['head' => $head->name]);
            }

            if (! in_array((int) $plan->id, $datedPlanIds, true)) {
                return __(':head has no due dates in this session (:plan)', ['head' => $head->name, 'plan' => $plan->name]);
            }
        }

        return null;
    }

    /** An active group of this school, its heads loaded - or a refusal on `group`. */
    private function activeGroup(int $groupId): FeeGroup
    {
        $group = FeeGroup::query()
            ->active()
            ->with(['heads' => fn ($q) => $q->with('plan')])
            ->find($groupId);

        if ($group === null) {
            throw DomainRefusal::forField('group', __('That fee group is not in use in this school.'));
        }

        return $group;
    }

    /** "Tuition has ..." stays capitalised; "No heads ..." does not. */
    private function lowerFirst(string $reason): string
    {
        return str_starts_with($reason, 'No ') ? 'n'.substr($reason, 1) : $reason;
    }

    /** "₹12,000", or "₹12,000.50" when there are paise. */
    private function rupees(float $amount): string
    {
        return Money::rupees($amount, paise: fmod(round($amount * 100), 100.0) !== 0.0);
    }
}
