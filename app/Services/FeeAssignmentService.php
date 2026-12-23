<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeStructureLine;
use App\Models\FeeStructureVersion;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which price list each student is on, and putting them on one by hand
 * (M08-23, the override screen - Fee setup → Assign to students).
 *
 * The wizard prices classes; this is where a school sees the children. Three
 * things it does, each through FeeLedgerService so nothing here decides what
 * a bill is:
 *
 *   - **assign the matching list** to students on none - exactly what
 *     `fees:assign` does (FeeLedgerService::assignAndBill), one student per
 *     transaction, so one refusal does not undo the other forty;
 *   - **change** a student to any live list - a MANUAL assignment with a
 *     reason, the old one cancelled first (refused once money was taken on
 *     it), all in one transaction;
 *   - **remove** an assignment, with a reason.
 *
 * "Current" is the student's active assignment on an ordinary price list. An
 * add-on (the bus, the hostel) is given one student at a time on top of it -
 * `addAddon` / `removeAddon` - and is never the current list: changing or
 * removing the main list leaves the student's add-ons alone.
 *
 * `preview` says what a list would bill a student before anybody is put on
 * it, from the same plan `raiseDemands` writes (FeeLedgerService::planDemands).
 */
class FeeAssignmentService
{
    /** No active assignment on an ordinary price list. */
    public const NOT_ASSIGNED = 'NOT_ASSIGNED';

    /** On the list their class, category and stream match. */
    public const MATCHES = 'MATCHES';

    /** On a list, but not the one they match today - or they match none. */
    public const DIFFERS = 'DIFFERS';

    public function __construct(
        private readonly FeeLedgerService $ledger,
        private readonly FeeStructureService $structures,
        private readonly FeeCalculationService $calculator,
    ) {}

    /**
     * Bring a student's ledger up to the rules right after their bill
     * changes - concessions, and the late fee the counter would charge on a
     * line already past its date - so every page that adds up the ledger
     * shows the new figure now, not after the nightly run (owner, 2026-11-24).
     */
    private function settle(Student $student, AcademicSession $session): void
    {
        $this->calculator->refresh($student, now(), (int) $session->id);
    }

    /**
     * The day a price list is asked about: today, kept inside the session.
     *
     * Today, as `fees:assign` asks - a list corrected in June is in force from
     * June (ADR-011). But a session being set up in March for April has no
     * list in force "today" at all, and a finished one has nothing after its
     * last day, so the date is held to the session's own dates.
     */
    public function asAt(AcademicSession $session): Carbon
    {
        $today = Carbon::parse(now())->startOfDay();

        return match (true) {
            $today->lt($session->starts_on) => $session->starts_on->copy()->startOfDay(),
            $today->gt($session->ends_on) => $session->ends_on->copy()->startOfDay(),
            default => $today,
        };
    }

    /**
     * Every student on the roll, with the list they are on and the list they
     * match.
     *
     * Two queries for the roll and its assignments, and one price-list lookup
     * per distinct (class, stream, category) - forty or so for a whole school,
     * not one per child.
     *
     * @return Collection<int, array{
     *     student_id: int, enrollment_id: int, name: string, admission_no: ?string,
     *     roll_no: ?string, class: string, category: ?string,
     *     current: array{assignment_id: int, version_id: int, structure_id: int, name: string, billed: float, source: string, note: ?string}|null,
     *     matching: array{version_id: int, structure_id: int, name: string, annual: float}|null,
     *     problem: ?string, state: string, addons: list<string>
     * }>
     */
    public function roster(AcademicSession $session, ?int $classId = null, ?int $sectionId = null, string $search = ''): Collection
    {
        $on = $this->asAt($session);

        $roll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->when($classId, fn ($q) => $q->where('school_class_id', $classId))
            ->when($classId && $sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->whereHas('student', fn ($q) => $q->search($search))
            ->with(['student', 'schoolClass', 'section'])
            ->get();

        $current = $this->currentAssignments($session, $roll->pluck('student_id')->all());
        $addons = $this->addonNames($session, $roll->pluck('student_id')->all());

        $matches = [];

        return $roll
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->map(function (Enrollment $enrollment) use ($session, $on, $current, $addons, &$matches) {
                /** @var Student $student */
                $student = $enrollment->student;
                $key = $enrollment->school_class_id.':'.$enrollment->stream_id.':'.$student->category_id;

                $matches[$key] ??= $this->match($enrollment, $student, $on, $session);

                $mine = $current->get($student->id);
                $match = $matches[$key]['version'];

                $state = match (true) {
                    $mine === null => self::NOT_ASSIGNED,
                    $match !== null && $match['structure_id'] === $mine['structure_id'] => self::MATCHES,
                    default => self::DIFFERS,
                };

                return [
                    'student_id' => $student->id,
                    'enrollment_id' => $enrollment->id,
                    'name' => $student->fullName(),
                    'admission_no' => $student->admission_no,
                    'roll_no' => $enrollment->roll_no !== null ? (string) $enrollment->roll_no : null,
                    'class' => $enrollment->classLabel(),
                    'category' => $student->lookupLabel('category_code'),
                    'current' => $mine,
                    'matching' => $match,
                    'problem' => $matches[$key]['problem'],
                    'state' => $state,
                    'addons' => $addons->get($student->id, []),
                ];
            })
            ->values();
    }

    /**
     * The price lists a student can be moved to: the version of each ordinary,
     * active structure in force on the day, with what it comes to for a year.
     *
     * @return Collection<int, array{version_id: int, structure_id: int, name: string, annual: float}>
     */
    public function liveLists(AcademicSession $session): Collection
    {
        return $this->liveVersions($session, addon: false)
            ->map(fn (FeeStructureVersion $v) => $this->describe($v))
            ->values();
    }

    /**
     * Put each of these students on the list they match and bill them - what
     * `fees:assign` does, for the students somebody picked.
     *
     * A student already on a list is left alone: giving them the matching one
     * as well would bill them twice. Moving them is "Change price list".
     *
     * @param  list<int>  $studentIds
     * @return array{assigned: int, amount: float, already: int, unpriced: list<string>, refused: array<string, string>}
     */
    public function assignMatching(AcademicSession $session, array $studentIds): array
    {
        $this->refuseIfClosed($session);

        $on = $this->asAt($session)->toDateString();
        $result = ['assigned' => 0, 'amount' => 0.0, 'already' => 0, 'unpriced' => [], 'refused' => []];

        $onRoll = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->whereIn('student_id', $studentIds)
            ->pluck('student_id')
            ->all();

        $assigned = $this->currentAssignments($session, $onRoll);

        foreach (Student::whereIn('id', $onRoll)->orderBy('first_name')->orderBy('last_name')->get() as $student) {
            if ($assigned->has($student->id)) {
                $result['already']++;

                continue;
            }

            try {
                $raised = DB::transaction(function () use ($student, $on, $session) {
                    $raised = $this->ledger->assignAndBill($student, $on, $session->id);

                    if ($raised !== null) {
                        $this->settle($student, $session);
                    }

                    return $raised;
                });
            } catch (DomainRefusal $refusal) {
                $result['refused'][$student->fullName()] = $refusal->getMessage();

                continue;
            } catch (UniqueConstraintViolationException) {
                // Somebody at the next desk assigned them a moment ago - the
                // unique key refused the second row, and their transaction
                // rolled back. They are on the list, once.
                $result['already']++;

                continue;
            }

            if ($raised === null) {
                $result['unpriced'][] = $student->fullName();

                continue;
            }

            $result['assigned']++;
            $result['amount'] += (float) $raised->sum('gross_amount');
        }

        $result['amount'] = round($result['amount'], 2);

        return $result;
    }

    /**
     * Every student on the roll of a class (and section) with no list yet -
     * what "Assign all not assigned" acts on.
     *
     * @return list<int>
     */
    public function unassignedIds(AcademicSession $session, ?int $classId = null, ?int $sectionId = null): array
    {
        return $this->roster($session, $classId, $sectionId)
            ->where('state', self::NOT_ASSIGNED)
            ->pluck('student_id')
            ->all();
    }

    /**
     * Move a student to another price list, by hand, for a reason.
     *
     * One transaction: the old assignment is cancelled (its charges reversed,
     * never deleted) and the new one made MANUAL with the reason as its note,
     * and billed. If money was already taken on the old one, cancelling it is
     * refused and nothing changes - that is a refund first.
     */
    public function change(AcademicSession $session, Student $student, int $versionId, string $reason): FeeAssignment
    {
        $this->refuseIfClosed($session);
        $reason = $this->reason($reason);

        $version = $this->liveVersion($session, $versionId, addon: false);
        $enrollmentId = $this->enrollmentId($session, $student);

        return DB::transaction(function () use ($session, $student, $version, $reason, $enrollmentId) {
            // Locked, so two people changing the same child at once cannot
            // both cancel the old list and leave two new ones.
            $old = $this->currentQuery($session, [$student->id])->lockForUpdate()->get();

            if ($old->contains('fee_structure_version_id', $version->id)) {
                throw new DomainRefusal(__(':student is already on ":structure".', ['student' => $student->fullName(), 'structure' => $version->structure->name]));
            }

            foreach ($old as $assignment) {
                $this->ledger->cancelAssignment($assignment, $reason);
            }

            $new = $this->ledger->assign($student, $version, FeeAssignment::MANUAL, $reason, $enrollmentId);
            $this->ledger->raiseDemands($new, $this->asAt($session)->toDateString());
            $this->settle($student, $session);

            return $new;
        });
    }

    /**
     * Take a student off their price list, for a reason. Their unpaid bill is
     * reversed; refused once money has been taken on it.
     */
    public function remove(AcademicSession $session, FeeAssignment $assignment, string $reason): FeeAssignment
    {
        $this->refuseIfClosed($session);
        $reason = $this->reason($reason);

        if (! $assignment->isActive() || $assignment->academic_session_id !== $session->id) {
            throw new DomainRefusal(__('That fee assignment is not live this session.'));
        }

        if ($this->isAddon($assignment)) {
            throw new DomainRefusal(__('That is an add-on, not the student\'s price list. Take it off from their add-ons.'));
        }

        return $this->ledger->cancelAssignment($assignment, $reason);
    }

    /**
     * What putting this student on this price list would bill them, without
     * writing anything.
     *
     * The same plan `raiseDemands` writes, so the figure on the confirm dialog
     * is the figure on the bill: the new-admission window and each head's
     * applies-to, a mid-year admission billed from the instalment they join
     * in, a once-a-year charge moved there. Gross, before any concession.
     *
     * `annual` is what this student would be billed in the year - not the
     * list's total, which counts an admission fee a continuing child never
     * pays. `skipped_heads` names the heads on the list they would not be
     * charged at all.
     *
     * @return array{
     *     version_id: int, name: string, annual: float,
     *     instalments: list<array{name: string, due_date: string, amount: float, lines: list<array{head: string, amount: float}>}>,
     *     first_due: ?string, first_amount: float, skipped_heads: list<string>
     * }
     */
    public function preview(AcademicSession $session, Student $student, int $versionId): array
    {
        $version = $this->liveVersion($session, $versionId, addon: null);
        $plan = $this->ledger->planDemands($version, $student, $session);

        $bySeq = [];

        foreach ($plan as $line) {
            if ($line['instalment'] === null || $line['due_date'] === null) {
                throw $this->ledger->undatedInstalment($line['seq'], $version);
            }

            $bySeq[$line['seq']] ??= [
                'name' => (string) $line['instalment']->name,
                'due_date' => $line['due_date']->toDateString(),
                'amount' => 0.0,
                'lines' => [],
            ];

            $bySeq[$line['seq']]['amount'] = round($bySeq[$line['seq']]['amount'] + $line['amount'], 2);
            $bySeq[$line['seq']]['lines'][] = ['head' => (string) $line['head']->name, 'amount' => round($line['amount'], 2)];
        }

        ksort($bySeq);
        $instalments = array_values($bySeq);

        $charged = array_map(fn (array $line) => $line['head']->id, $plan);

        $skipped = $version->lines
            ->filter(fn (FeeStructureLine $line) => (float) $line->amount > 0
                && $line->head !== null
                && ! in_array($line->fee_head_id, $charged, true))
            ->map(fn (FeeStructureLine $line) => (string) $line->head?->name)
            ->unique()
            ->values()
            ->all();

        return [
            'version_id' => $version->id,
            'name' => $version->structure->name,
            'annual' => round(array_sum(array_column($instalments, 'amount')), 2),
            'instalments' => $instalments,
            'first_due' => $instalments[0]['due_date'] ?? null,
            'first_amount' => $instalments[0]['amount'] ?? 0.0,
            'skipped_heads' => $skipped,
        ];
    }

    /**
     * The add-on lists live this session - transport routes, the hostel -
     * with what each comes to for a year.
     *
     * @return Collection<int, array{id: int, name: string, annual: float}>
     */
    public function liveAddons(AcademicSession $session): Collection
    {
        return $this->liveVersions($session, addon: true)
            ->map(fn (FeeStructureVersion $v) => [
                'id' => $v->id,
                'name' => $v->structure->name,
                'annual' => round((float) $v->lines_sum_amount, 2),
            ])
            ->values();
    }

    /**
     * The student's live add-ons this session, oldest first.
     *
     * @return Collection<int, FeeAssignment>
     */
    public function addonsFor(AcademicSession $session, int $studentId): Collection
    {
        return $this->addonQuery($session, [$studentId])
            ->with('version.structure')
            ->orderBy('id')
            ->get();
    }

    /**
     * Put a student on an add-on list and bill it, in one transaction.
     *
     * Idempotent: a student already on this add-on gets the same assignment
     * back and is not billed twice. A student on another version of the same
     * add-on (last term's bus fare) is refused - that would be two bus fees.
     */
    public function addAddon(AcademicSession $session, Student $student, int $versionId): FeeAssignment
    {
        $this->refuseIfClosed($session);

        $version = $this->liveVersion($session, $versionId, addon: true);
        $enrollmentId = $this->enrollmentId($session, $student);

        try {
            return DB::transaction(function () use ($session, $student, $version, $enrollmentId) {
                // Locked, so two desks adding the bus at once cannot both pass
                // the "already on it" check.
                $mine = $this->addonQuery($session, [$student->id])
                    ->with('version.structure')
                    ->lockForUpdate()
                    ->get();

                $same = $mine->firstWhere('fee_structure_version_id', $version->id);

                if ($same === null) {
                    $rival = $mine->first(fn (FeeAssignment $a) => $a->version->fee_structure_id === $version->fee_structure_id);

                    if ($rival !== null) {
                        throw new DomainRefusal(__(':student is already on ":structure".', ['student' => $student->fullName(), 'structure' => $version->structure->name]));
                    }
                }

                $assignment = $same ?? $this->ledger->assign($student, $version, FeeAssignment::MANUAL, null, $enrollmentId);
                $this->ledger->raiseDemands($assignment, $this->asAt($session)->toDateString());
                $this->settle($student, $session);

                return $assignment;
            });
        } catch (UniqueConstraintViolationException) {
            // The next desk added it a moment ago and its transaction won; the
            // student is on the add-on, once.
            return $this->addonQuery($session, [$student->id])
                ->where('fee_structure_version_id', $version->id)
                ->firstOrFail();
        }
    }

    /**
     * Take an add-on off a student, for a reason. Its unpaid charges are
     * reversed; refused once money has been taken on it.
     */
    public function removeAddon(AcademicSession $session, FeeAssignment $assignment, string $reason): FeeAssignment
    {
        $this->refuseIfClosed($session);
        $reason = $this->reason($reason);

        if (! $assignment->isActive() || $assignment->academic_session_id !== $session->id) {
            throw new DomainRefusal(__('That add-on is not live this session.'));
        }

        if (! $this->isAddon($assignment)) {
            throw new DomainRefusal(__('That is the student\'s price list, not an add-on.'));
        }

        return $this->ledger->cancelAssignment($assignment, $reason);
    }

    /** The active assignment of one student this session, if any. */
    public function currentFor(AcademicSession $session, int $studentId): ?FeeAssignment
    {
        return $this->currentQuery($session, [$studentId])->with('version.structure')->first();
    }

    public function refuseIfClosed(AcademicSession $session): void
    {
        if ($session->isClosed()) {
            throw new DomainRefusal(__('The :session session is closed. Its fee assignments no longer change.', ['session' => $session->name]));
        }
    }

    // -------------------------------------------------------------- internal

    /**
     * @param  list<int>  $studentIds
     * @return Builder<FeeAssignment>
     */
    private function currentQuery(AcademicSession $session, array $studentIds): Builder
    {
        return FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $studentIds)
            ->active()
            ->whereHas('version.structure', fn ($q) => $q->where('is_addon', false));
    }

    /**
     * @param  list<int>  $studentIds
     * @return Builder<FeeAssignment>
     */
    private function addonQuery(AcademicSession $session, array $studentIds): Builder
    {
        return FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('student_id', $studentIds)
            ->active()
            // Setup add-ons only: head-wise fees have their own screen and list.
            ->whereHas('version.structure', fn ($q) => $q->where('is_addon', true)->fromSetup());
    }

    /**
     * The names of each student's live add-ons, in one query.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, list<string>>
     */
    private function addonNames(AcademicSession $session, array $studentIds): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        return $this->addonQuery($session, $studentIds)
            ->with('version.structure')
            ->orderBy('id')
            ->get()
            ->groupBy('student_id')
            ->map(fn (Collection $rows) => $rows
                ->map(fn (FeeAssignment $a) => (string) $a->version->structure->name)
                ->values()
                ->all());
    }

    private function isAddon(FeeAssignment $assignment): bool
    {
        return (bool) FeeStructureVersion::query()
            ->whereKey($assignment->fee_structure_version_id)
            ->whereHas('structure', fn ($q) => $q->where('is_addon', true))
            ->exists();
    }

    /**
     * Each structure's version in force on the day - ordinary lists or add-ons.
     *
     * @return Collection<int, FeeStructureVersion>
     */
    private function liveVersions(AcademicSession $session, bool $addon): Collection
    {
        $on = $this->asAt($session)->toDateString();

        return FeeStructureVersion::query()
            ->published()
            ->where('academic_session_id', $session->id)
            ->whereDate('effective_from', '<=', $on)
            // A head given by hand is an add-on underneath, one per head and
            // amount - not something anybody picks from a list.
            ->whereHas('structure', fn ($q) => $q->where('is_active', true)->where('is_addon', $addon)->fromSetup())
            ->with('structure')
            ->withSum('lines', 'amount')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get()
            ->unique('fee_structure_id')
            ->sortBy(fn (FeeStructureVersion $v) => $v->structure->name)
            ->values();
    }

    /**
     * A published version of an active structure in this session - an
     * ordinary list, an add-on, or (null) either - or a refusal.
     */
    private function liveVersion(AcademicSession $session, int $versionId, ?bool $addon): FeeStructureVersion
    {
        $version = FeeStructureVersion::query()
            ->published()
            ->where('academic_session_id', $session->id)
            ->whereHas('structure', fn ($q) => $q->where('is_active', true)
                ->when($addon !== null, fn ($q) => $q->where('is_addon', $addon)))
            ->with(['structure.plan', 'lines.head'])
            ->find($versionId);

        if ($version === null) {
            throw DomainRefusal::forField('versionId', $addon === true
                ? __('Pick an add-on that is live this session.')
                : __('Pick a price list that is live this session.'));
        }

        return $version;
    }

    /** The student's enrolment this session, or a refusal. */
    private function enrollmentId(AcademicSession $session, Student $student): int
    {
        $enrollmentId = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('student_id', $student->id)
            ->where('status', 'ACTIVE')
            ->value('id');

        if ($enrollmentId === null) {
            throw new DomainRefusal(__(':student is not on the roll this session.', ['student' => $student->fullName()]));
        }

        return (int) $enrollmentId;
    }

    /**
     * Each student's live assignment, with what it has billed.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, array{assignment_id: int, version_id: int, structure_id: int, name: string, billed: float, source: string, note: ?string}>
     */
    private function currentAssignments(AcademicSession $session, array $studentIds): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        return $this->currentQuery($session, $studentIds)
            ->with('version.structure')
            ->withSum('demands', 'gross_amount')
            ->orderBy('id')
            ->get()
            ->keyBy('student_id')
            ->map(fn (FeeAssignment $a) => [
                'assignment_id' => $a->id,
                'version_id' => $a->fee_structure_version_id,
                'structure_id' => $a->version->fee_structure_id,
                'name' => $a->version->structure->name,
                // What this child was actually billed - not the list's total,
                // which counts an admission fee a continuing child never pays.
                'billed' => round((float) $a->demands_sum_gross_amount, 2),
                'source' => $a->source,
                'note' => $a->note,
            ]);
    }

    /**
     * The list a student matches, or why there is none.
     *
     * @return array{version: array{version_id: int, structure_id: int, name: string, annual: float}|null, problem: ?string}
     */
    private function match(Enrollment $enrollment, Student $student, Carbon $on, AcademicSession $session): array
    {
        try {
            $version = $this->structures->versionFor(
                $enrollment->school_class_id,
                $student->category_id,
                $on,
                $session->id,
                $enrollment->stream_id,
            );
        } catch (DomainRefusal $refusal) {
            // Two lists claim them equally: said, not guessed.
            return ['version' => null, 'problem' => $refusal->getMessage()];
        }

        if ($version === null) {
            return ['version' => null, 'problem' => null];
        }

        $version->loadSum('lines', 'amount');

        return ['version' => $this->describe($version), 'problem' => null];
    }

    /** @return array{version_id: int, structure_id: int, name: string, annual: float} */
    private function describe(FeeStructureVersion $version): array
    {
        return [
            'version_id' => $version->id,
            'structure_id' => $version->fee_structure_id,
            'name' => $version->structure->name,
            'annual' => round((float) $version->lines_sum_amount, 2),
        ];
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why - it is kept with the assignment.'));
        }

        if (mb_strlen($reason) > 200) {
            throw DomainRefusal::forField('reason', __('Keep the reason under 200 characters.'));
        }

        return $reason;
    }
}
