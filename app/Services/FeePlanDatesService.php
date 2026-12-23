<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\FeeStructureLine;
use App\Models\FeeStructureVersion;
use App\Models\Student;
use App\Models\StudentRteDemand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An instalment plan's due dates, as the class fee chart edits them (owner,
 * 2026-10-13: "installment add karne ka option is layout main hi shortcut").
 *
 *   - **ready-made plans** (makePlan): Once, Four quarters, Every month, Two
 *     terms - laid out on the 10th of each period's first month, named the way
 *     a school's fee chart names them ("April-June"). "+ Fee head" offers the
 *     ones the school does not have yet.
 *   - **the dates of a plan** (saveInstalments): a row per instalment - name,
 *     due date, grace days. Rows may be added, taken out, renamed and moved.
 *     Once students are billed on the plan, a name or a date changes no bill
 *     (a receipt copies what it prints; a bill keeps the date it was raised
 *     with), and an instalment added or taken away works every bill on the
 *     plan out again over the new count (owner, 2026-10-15: "bill ulta
 *     karo") - the yearly total stays the same. Money taken on the plan, with
 *     the receipt standing, locks it altogether.
 *
 * Every write goes through FeeStructureService, the same calls the old Fee
 * setup step 2 made.
 */
class FeePlanDatesService
{
    /** Short month names as a school's fee chart writes them. */
    private const MONTHS = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'April', 5 => 'May', 6 => 'June', 7 => 'July', 8 => 'Aug', 9 => 'Sept', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'];

    /** Days after a due date before the late fee - the default for a new plan. */
    public const GRACE_DAYS = 7;

    /** The cycles "+ Fee head" can make in one press, in the order offered. */
    public const QUICK_CYCLES = [FeePlan::ONE_TIME, FeePlan::QUARTERLY, FeePlan::MONTHLY, FeePlan::TERMLY];

    public function __construct(
        private readonly FeeStructureService $fees,
        private readonly FeeAssignmentService $assignments,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * What each quick cycle is called on the screen, and its plan's name.
     *
     * @return array<string, array{label: string, name: string, dates: int}>
     */
    public static function quickCycles(): array
    {
        return [
            FeePlan::ONE_TIME => ['label' => __('Once'), 'name' => 'One time', 'dates' => 1],
            FeePlan::QUARTERLY => ['label' => __('Four quarters'), 'name' => 'Quarterly', 'dates' => 4],
            FeePlan::MONTHLY => ['label' => __('Every month'), 'name' => 'Monthly', 'dates' => 12],
            FeePlan::TERMLY => ['label' => __('Two terms'), 'name' => 'Two terms', 'dates' => 2],
        ];
    }

    /**
     * The quick cycles the school has no active plan for - an existing
     * "Quarterly" is picked from the list, not made twice.
     *
     * @return array<string, array{label: string, name: string, dates: int}>
     */
    public function missingQuickCycles(): array
    {
        $have = FeePlan::query()->where('is_active', true)->pluck('cycle')->all();

        return array_filter(self::quickCycles(), fn (string $cycle) => ! in_array($cycle, $have, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Make a plan of one of the quick cycles, with its dates in the session.
     * The caller holds the transaction when it makes more than this.
     */
    public function makePlan(AcademicSession $session, string $cycle): FeePlan
    {
        $this->assignments->refuseIfClosed($session);

        $quick = self::quickCycles()[$cycle] ?? null;

        if ($quick === null) {
            throw DomainRefusal::forField('cycle', __('Choose Once, Four quarters, Every month or Two terms.'));
        }

        return DB::transaction(function () use ($session, $cycle, $quick) {
            $opens = Carbon::parse($session->starts_on)->startOfDay();
            // The 10th of the first month: no school's fee falls due on opening day.
            $tenth = $opens->day <= 10 ? $opens->copy()->day(10) : $opens->copy();

            $plan = $this->fees->savePlan([
                'code' => $this->freeCode(match ($cycle) {
                    FeePlan::ONE_TIME => 'ONE_TIME',
                    FeePlan::TERMLY => 'TERMS',
                    default => $cycle,
                }),
                'name' => $this->freeName($quick['name']),
                'cycle' => $cycle,
            ]);

            $names = [];
            $first = $cycle === FeePlan::ONE_TIME ? $opens : $tenth;

            for ($seq = 1; $seq <= $plan->instalment_count; $seq++) {
                $from = $first->copy()->addMonthsNoOverflow(((int) $plan->monthStep()) * ($seq - 1));

                $names[$seq] = self::periodName($cycle, $from) ?? 'One-time';
            }

            $this->fees->generateInstalments($plan, $session, $first, self::GRACE_DAYS, $names);

            $this->activity->log('fee.plan_made', sprintf('Made the instalment plan %s for %s', $plan->name, $session->name));

            return $plan->refresh();
        });
    }

    /**
     * What an instalment starting on this day is called on a fee chart:
     * "April-June" for a quarter, "April-Sept" for a term, "April" for a
     * month. Null for a cycle whose instalments have no period name.
     */
    public static function periodName(string $cycle, Carbon $from): ?string
    {
        return match ($cycle) {
            FeePlan::QUARTERLY => self::MONTHS[$from->month].'-'.self::MONTHS[$from->copy()->addMonthsNoOverflow(2)->month],
            FeePlan::TERMLY => self::MONTHS[$from->month].'-'.self::MONTHS[$from->copy()->addMonthsNoOverflow(5)->month],
            FeePlan::MONTHLY => $from->format('F'),
            default => null,
        };
    }

    /**
     * The plan's dates in the session, as the drawer edits them.
     *
     * @return list<array{seq: int, name: string, due_date: string, grace_days: int}>
     */
    public function rows(FeePlan $plan, AcademicSession $session): array
    {
        return FeePlanInstalment::query()
            ->where('fee_plan_id', $plan->id)
            ->where('academic_session_id', $session->id)
            ->orderBy('seq')
            ->get()
            ->map(fn (FeePlanInstalment $i) => [
                'seq' => (int) $i->seq,
                'name' => (string) $i->name,
                'due_date' => $i->due_date->toDateString(),
                'grace_days' => (int) $i->grace_days,
            ])
            ->values()
            ->all();
    }

    /**
     * Every due date in the session on a plan some active fee head uses, plan by
     * plan, as the Late fee tab lists them beside "late fee starts on".
     * Read only.
     *
     * @return list<array{plan: string, name: string, due_date: Carbon}>
     */
    public function calendar(AcademicSession $session): array
    {
        return FeePlanInstalment::query()
            ->with('plan:id,name,cycle')
            ->where('academic_session_id', $session->id)
            ->whereHas('plan', fn ($plan) => $plan->where('is_active', true))
            ->whereIn('fee_plan_id', FeeHead::query()->where('is_active', true)->whereNotNull('fee_plan_id')->select('fee_plan_id'))
            ->orderBy('fee_plan_id')
            ->orderBy('seq')
            ->get()
            ->map(fn (FeePlanInstalment $i) => [
                'plan' => (string) $i->plan?->name,
                'name' => (string) $i->name,
                'due_date' => $i->due_date->copy(),
                // A fee charged once is never late unless the school says so (Late fee tab).
                'one_time' => $i->plan?->cycle === FeePlan::ONE_TIME,
            ])
            ->values()
            ->all();
    }

    /**
     * The other heads that fall due on this plan - changing its dates
     * changes theirs too.
     *
     * @return list<string>
     */
    public function sharedWith(FeePlan $plan, ?int $exceptHeadId = null): array
    {
        return FeeHead::query()
            ->where('is_active', true)
            ->chargeable()
            ->where('fee_plan_id', $plan->id)
            ->when($exceptHeadId, fn ($q) => $q->whereKeyNot($exceptHeadId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->pluck('name')
            ->map(fn ($n) => (string) $n)
            ->all();
    }

    /**
     * Save the plan's dates in the session from the drawer's rows, in order.
     *
     * Not billed: the instalments are laid out again from the rows - one
     * added or taken out changes the count, and a plan whose count no longer
     * fits its cycle becomes Custom. Billed: the rows are updated in place,
     * and when the count changes every bill on the plan is worked out again
     * (rebillOverNewInstalments) - or refused, naming the student, where a
     * rule cannot do it (refuseRebill).
     *
     * @param  list<array{name?: mixed, due_date?: mixed, grace_days?: mixed}>  $rows
     */
    public function saveInstalments(FeePlan $plan, AcademicSession $session, array $rows): FeePlan
    {
        $this->assignments->refuseIfClosed($session);

        $rows = array_values($rows);
        $clean = $this->checkRows($rows);

        return DB::transaction(function () use ($plan, $session, $clean) {
            $plan = FeePlan::query()->lockForUpdate()->findOrFail($plan->id);

            if ($this->fees->planHasPayments($plan)) {
                $receipts = $this->fees->receiptsOnPlan($plan);

                throw new DomainRefusal(__(
                    'Fees have been collected on “:plan” (:receipts), so its dates are locked. To change them, cancel :which with a reason on the student\'s fee record first.',
                    [
                        'plan' => $plan->name,
                        'receipts' => trans_choice('{1}receipt :list|[2,*]receipts :list', $receipts->count(), [
                            'list' => $receipts->take(5)->pluck('receipt_no')->implode(', ').($receipts->count() > 5 ? ' '.__('and :count more', ['count' => $receipts->count() - 5]) : ''),
                        ]),
                        'which' => $receipts->count() === 1 ? __('that receipt') : __('those receipts'),
                    ],
                ));
            }

            $current = FeePlanInstalment::query()
                ->where('fee_plan_id', $plan->id)
                ->where('academic_session_id', $session->id)
                ->orderBy('seq')
                ->get();

            if ($this->fees->planIsBilled($plan)) {
                if ($current->isEmpty()) {
                    throw new DomainRefusal(__('Students have already been billed on this plan, and it has no dates in this session yet. Make a new plan for this session instead.'));
                }

                if ($current->count() === count($clean)) {
                    // Renamed or moved: a name is a label (a receipt copies
                    // what it prints), and a bill keeps the date it was
                    // raised with. No bill changes.
                    $plan = $this->fees->relayInstalments($plan, $session, $clean, $plan->cycle);
                } else {
                    $plan = $this->rebillOverNewInstalments($plan, $session, $clean);
                }
            } else {
                $count = count($clean);
                $cycle = $plan->cycle;

                // Four quarters with one taken out is not "quarterly" any more.
                if ($cycle !== FeePlan::CUSTOM && (FeePlan::COUNTS[$cycle] ?? null) !== $count) {
                    $cycle = FeePlan::CUSTOM;
                }

                $plan = $this->fees->savePlan([
                    'code' => $plan->code,
                    'name' => $plan->name,
                    'cycle' => $cycle,
                    'instalment_count' => $count,
                ], $plan);

                $names = [];
                foreach ($clean as $i => $row) {
                    $names[$i + 1] = $row['name'];
                }

                $this->fees->generateInstalments($plan, $session, $clean[0]['due_date'], $clean[0]['grace_days'], $names);

                // The generator lays the dates out evenly; put each where it was asked.
                foreach ($plan->instalments()->where('academic_session_id', $session->id)->get() as $instalment) {
                    $want = $clean[$instalment->seq - 1] ?? null;

                    if ($want !== null && ($want['due_date'] !== $instalment->due_date->toDateString() || $want['grace_days'] !== (int) $instalment->grace_days)) {
                        $this->fees->moveInstalment($instalment, $want['due_date'], $want['grace_days']);
                    }
                }
            }

            $this->activity->log('fee.plan_dates_saved', sprintf('Saved the dates of %s for %s: %d instalment(s)', $plan->name, $session->name, count($clean)));

            return $plan->refresh();
        });
    }

    /**
     * Who is billed on the plan in this session - the students with a bill
     * line on it still standing, and the heads of those lines - for the
     * drawer's confirm before the bills are worked out again.
     *
     * @return array{students: int, heads: list<string>}
     */
    public function billedOn(FeePlan $plan, AcademicSession $session): array
    {
        $lines = $this->standingOnPlan($plan, $session);

        return [
            'students' => $lines->pluck('student_id')->unique()->count(),
            'heads' => $lines->pluck('head')->filter()->unique('id')
                ->sortBy(fn (FeeHead $h) => [(int) $h->sort_order, $h->name])
                ->map(fn (FeeHead $h) => (string) $h->name)
                ->values()
                ->all(),
        ];
    }

    /**
     * Refused, with the student named, when a billed plan cannot be laid out
     * over a new number of instalments - so the drawer can say so before it
     * asks to confirm. saveInstalments asks the same again.
     */
    public function refuseNewCount(FeePlan $plan, AcademicSession $session, int $count): void
    {
        $this->refuseRebill($plan, $session, $count, $this->standingOnPlan($plan, $session));
    }

    /**
     * An instalment added to or taken away from a billed plan (owner,
     * 2026-10-15: "bill ulta karo"). Nothing is collected on it - the caller
     * has refused that. In one transaction:
     *
     *   1. every bill line on the plan this session still standing is
     *      cancelled, its entries reversed - never deleted
     *   2. the instalments are laid out from the rows; kept rows are updated
     *      in place (FeeStructureService::relayInstalments)
     *   3. each assignment is billed again on the new instalments, for the
     *      heads it was billed for, so the yearly fee is split over the new
     *      count and each student's total for the year stays what it was
     *   4. the concessions the rules give, and the late fee on the new due
     *      dates, are worked out again on the new lines straight away
     *      (FeeCalculationService::refresh), so every page shows them
     *      (owner, 2026-11-24)
     *
     * What cannot be worked out again by a rule is refused instead of
     * guessed - see refuseRebill.
     *
     * @param  list<array{name: string, due_date: string, grace_days: int}>  $clean
     */
    private function rebillOverNewInstalments(FeePlan $plan, AcademicSession $session, array $clean): FeePlan
    {
        $count = count($clean);
        $lines = $this->standingOnPlan($plan, $session);

        $this->refuseRebill($plan, $session, $count, $lines);

        $reason = sprintf('Instalments of %s changed to %d', $plan->name, $count);
        $ledger = app(FeeLedgerService::class);

        // Each assignment and the heads it was billed for, before anything moves.
        $billedHeads = [];

        foreach ($lines as $line) {
            $billedHeads[(int) $line->fee_assignment_id][(int) $line->fee_head_id] = (int) $line->fee_head_id;
            $ledger->cancelDemand($line, $reason);
        }

        $cycle = $plan->cycle;

        if ($cycle !== FeePlan::CUSTOM && (FeePlan::COUNTS[$cycle] ?? null) !== $count) {
            $cycle = FeePlan::CUSTOM;
        }

        $plan = $this->fees->relayInstalments($plan, $session, $clean, $cycle);

        $students = [];

        foreach (FeeAssignment::query()->whereIn('id', array_keys($billedHeads))->orderBy('id')->get() as $assignment) {
            $ledger->rebillOnNewInstalments($assignment, array_values($billedHeads[(int) $assignment->id]), $reason);
            $students[(int) $assignment->student_id] = true;
        }

        $calculator = app(FeeCalculationService::class);

        foreach (Student::query()->whereIn('id', array_keys($students))->get() as $student) {
            // Concessions and the late fee on the new due dates, now: every
            // page reads the ledger, so it must not wait for the nightly run
            // (owner, 2026-11-24). refresh() posts a line's concession before
            // its late fee, so the fine is charged on the net figure.
            $calculator->refresh($student, now(), (int) $session->id);
        }

        $this->activity->log('fee.plan_rebilled', sprintf(
            'Changed %s for %s to %d instalment(s) and worked out again the bills of %d student(s)',
            $plan->name,
            $session->name,
            $count,
            count($students),
        ));

        return $plan;
    }

    /**
     * Every bill line on the plan in this session still standing: on one of
     * its instalments, or on a price list that falls due on it.
     *
     * @return Collection<int, FeeDemand>
     */
    private function standingOnPlan(FeePlan $plan, AcademicSession $session): Collection
    {
        $instalments = FeePlanInstalment::query()
            ->where('fee_plan_id', $plan->id)
            ->where('academic_session_id', $session->id)
            ->select('id');

        $assignments = FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->whereHas('version.structure', fn ($q) => $q->where('fee_plan_id', $plan->id))
            ->select('id');

        return FeeDemand::query()
            ->where('academic_session_id', $session->id)
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->where(fn ($q) => $q->whereIn('fee_plan_instalment_id', $instalments)->orWhereIn('fee_assignment_id', $assignments))
            ->with(['student', 'head', 'assignment'])
            ->orderBy('student_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * What a rule cannot work out again is refused, with the student named,
     * rather than guessed (owner, 2026-10-15):
     *
     *   - the plan billed in another session too: its count is the plan's,
     *     so that session's bills would no longer add up
     *   - a once-a-year charge pinned to an instalment that would be gone
     *   - a fee paid month by month (a split), or one the government pays
     *     under RTE
     *   - a discount typed at the counter, a waiver, a correction or a
     *     refund on a line - each was given to that one line by a person
     *   - a line carried forward or written off
     *
     * A concession given by a rule and a late fee are worked out again, so
     * they do not stop it.
     *
     * @param  Collection<int, FeeDemand>  $lines
     */
    private function refuseRebill(FeePlan $plan, AcademicSession $session, int $count, Collection $lines): void
    {
        $elsewhere = FeeStructureVersion::query()
            ->whereNotNull('locked_at')
            ->where('academic_session_id', '!=', $session->id)
            ->whereHas('structure', fn ($q) => $q->where('fee_plan_id', $plan->id))
            ->value('academic_session_id');

        if ($elsewhere !== null) {
            throw new DomainRefusal(__(
                'Students were billed on “:plan” in :session too, so an instalment cannot be added or taken away. Make a new plan for this session instead.',
                [
                    'plan' => $plan->name,
                    'session' => AcademicSession::query()->whereKey($elsewhere)->value('name') ?? __('another session'),
                ],
            ));
        }

        $pinned = FeeStructureLine::query()
            ->whereNotNull('instalment_seq')
            ->where('instalment_seq', '>', $count)
            ->whereHas('version', fn ($q) => $q->where('academic_session_id', $session->id)
                ->whereHas('structure', fn ($s) => $s->where('fee_plan_id', $plan->id)))
            ->with('head')
            ->first();

        if ($pinned !== null) {
            throw new DomainRefusal(__(
                ':head is charged on instalment :count, so the plan needs at least :count instalments.',
                [
                    'head' => $pinned->head?->name ?? __('A fee'),
                    'count' => (int) $pinned->instalment_seq,
                ],
            ));
        }

        if ($lines->isEmpty()) {
            return;
        }

        $ids = $lines->pluck('id')->all();
        $who = fn (FeeDemand $line) => $line->student?->fullName() ?? __('A student');

        foreach ($lines as $line) {
            if ($line->isSplit() || $line->isSplitPart()) {
                throw new DomainRefusal(__(
                    ':student pays :head month by month, so an instalment cannot be added or taken away. Put the months back on the student\'s fee record first.',
                    [
                        'student' => $who($line),
                        'head' => $line->head?->name ?? __('a fee'),
                    ],
                ));
            }

            if ($line->status !== FeeDemand::OPEN || $line->assignment === null || ! $line->assignment->isActive()) {
                throw new DomainRefusal(__(
                    'The :head bill of :student is closed (:status), so an instalment cannot be added or taken away.',
                    [
                        'head' => $line->head?->name ?? __('fee'),
                        'student' => $who($line),
                        'status' => mb_strtolower(str_replace('_', ' ', (string) $line->status)),
                    ],
                ));
            }
        }

        $rte = StudentRteDemand::query()->whereIn('fee_demand_id', $ids)->with('demand.student')->first();

        if ($rte !== null) {
            throw new DomainRefusal(__(
                'The government pays part of :student\'s fee on this plan (RTE), so an instalment cannot be added or taken away.',
                [
                    'student' => $rte->demand?->student?->fullName() ?? __('a student'),
                ],
            ));
        }

        // Each entry still standing on these lines that no rule posted.
        $byHand = FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', $ids)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversedBy')
            ->whereNot(fn ($q) => $q->whereIn('type', [FeeLedgerEntry::CHARGE, FeeLedgerEntry::FINE])
                ->orWhere(fn ($c) => $c->where('type', FeeLedgerEntry::CONCESSION)
                    ->where(fn ($r) => $r->whereNull('reference_type')
                        ->orWhereNotIn('reference_type', [FeeLedgerEntry::REF_RTE_SHORTFALL, FeeLedgerEntry::REF_COUNTER_CONCESSION]))))
            ->orderBy('id')
            ->first();

        if ($byHand !== null) {
            $line = $lines->firstWhere('id', $byHand->fee_demand_id);

            throw new DomainRefusal(match (true) {
                $byHand->type === FeeLedgerEntry::RTE_TRANSFER || $byHand->reference_type === FeeLedgerEntry::REF_RTE_SHORTFALL => __(
                    'The government pays part of :student\'s fee on this plan (RTE), so an instalment cannot be added or taken away.',
                    [
                        'student' => $who($line),
                    ],
                ),
                $byHand->type === FeeLedgerEntry::CONCESSION => __(
                    ':student was given a discount at the counter on :head, so an instalment cannot be added or taken away. Take that discount back on the student\'s fee record first.',
                    [
                        'student' => $who($line),
                        'head' => $line->head?->name ?? __('a fee'),
                    ],
                ),
                default => __(
                    ':student\'s :head bill has :entry on it, so an instalment cannot be added or taken away.',
                    [
                        'student' => $who($line),
                        'head' => $line->head?->name ?? __('fee'),
                        'entry' => match ($byHand->type) {
                            FeeLedgerEntry::WAIVER => __('a waiver'),
                            FeeLedgerEntry::ADJUSTMENT => __('a correction'),
                            FeeLedgerEntry::PAYMENT => __('a payment'),
                            FeeLedgerEntry::REFUND => __('a refund'),
                            FeeLedgerEntry::CARRY_FORWARD => __('an amount brought from last year'),
                            default => __('a change made by hand'),
                        },
                    ],
                ),
            });
        }
    }

    /**
     * Each row checked - a name, a real date, grace between 0 and 180 - and
     * the dates in order. The first problem is refused with its row.
     *
     * @param  list<array{name?: mixed, due_date?: mixed, grace_days?: mixed}>  $rows
     * @return list<array{name: string, due_date: string, grace_days: int}>
     */
    public function checkRows(array $rows): array
    {
        if ($rows === []) {
            throw DomainRefusal::forField('rows', __('A plan needs at least one instalment.'));
        }

        if (count($rows) > 24) {
            throw DomainRefusal::forField('rows', __('A plan has at most 24 instalments.'));
        }

        $clean = [];
        $previous = null;

        foreach ($rows as $i => $row) {
            $n = $i + 1;
            $name = preg_replace('/\s+/u', ' ', trim((string) ($row['name'] ?? ''))) ?? '';

            if ($name === '' || mb_strlen($name) > 60) {
                throw DomainRefusal::forField("rows.{$i}.name", $name === ''
                    ? __('Instalment :number needs a name, such as "April-June".', ['number' => $n])
                    : __('Keep the name of instalment :number under 60 characters.', ['number' => $n]));
            }

            $typed = trim((string) ($row['due_date'] ?? ''));

            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $typed) || ! checkdate((int) substr($typed, 5, 2), (int) substr($typed, 8, 2), (int) substr($typed, 0, 4))) {
                throw DomainRefusal::forField("rows.{$i}.due_date", __('Give :name a due date.', ['name' => $name]));
            }

            $grace = $row['grace_days'] ?? self::GRACE_DAYS;

            if (! is_numeric($grace) || (int) $grace != $grace || (int) $grace < 0 || (int) $grace > 180) {
                throw DomainRefusal::forField("rows.{$i}.grace_days", __('Grace days for :name are a whole number from 0 to 180.', ['name' => $name]));
            }

            $due = Carbon::parse($typed);

            // A later instalment before an earlier one is a typo, and it would bill the year out of order.
            if ($previous !== null && $due->lt($previous)) {
                throw DomainRefusal::forField("rows.{$i}.due_date", __(':name falls due before the instalment above it. Put the dates in order.', ['name' => $name]));
            }

            $previous = $due;
            $clean[] = ['name' => $name, 'due_date' => $typed, 'grace_days' => (int) $grace];
        }

        return $clean;
    }

    /** A code no plan of the school holds, a retired one included. */
    private function freeCode(string $base): string
    {
        $code = $base;
        $n = 2;

        while (FeePlan::query()->where('code', $code)->exists()) {
            $code = substr($base, 0, 14).$n++;
        }

        return $code;
    }

    /** "Quarterly", or "Quarterly 2" when a plan (a retired one too) has the name. */
    private function freeName(string $base): string
    {
        $name = $base;
        $n = 2;

        while (FeePlan::query()->where('name', $name)->exists()) {
            $name = $base.' '.$n++;
        }

        return $name;
    }
}
