<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeDemand;
use App\Models\FeeInstalmentSplit;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\Student;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Pay monthly instead of quarterly" for one student, or for every brother
 * and sister (owner 2026-10-13, plan section 4 Hissa E).
 *
 * A quarter of 7,500 due on 10 July becomes July 2,500 (10 July), August
 * 2,500 (10 August) and September 2,500 (10 September). Nothing is edited or
 * deleted in the ledger (ADR-009):
 *
 *   - what is still owed on the quarter is moved off it with an adjustment
 *     marked with the split (FeeLedgerService::moveToMonths), and the quarter
 *     becomes SPLIT. Its `gross_amount` keeps only what stayed on it - what
 *     was paid, or given as a concession, before the split - so every report
 *     that adds up bill lines (billed, assigned, dues) reads the same total
 *     before and after
 *   - one new bill line per calendar month the quarter covers, pointing back
 *     at it (`split_from_id`, `split_part`), each with a charge marked with
 *     the split (FeeLedgerService::chargeSplitMonth). The amount is rounded to
 *     the rupee and the last month takes the rest (1,000 -> 333, 333, 334)
 *
 * So the student's ledger total does not move, and accounts hear nothing:
 * accounts are on a cash basis (FeePoster) and post only money that arrives
 * or leaves - a receipt against a month posts to the same fee head's income.
 *
 * What is never split: a line fully paid, a once-a-year head (an admission
 * fee), a one-off charge, a line of a plan that is already monthly, an RTE
 * student's lines (the government pays them), and a line with a late fee
 * still owed on it - collect or waive that first, so no fine is ever charged
 * on a fine. A part-paid quarter has only its balance split. A concession
 * the quarter had is inside that balance; one given later is spread over the
 * months by FeeCalculationService.
 *
 * Undo puts the quarter back while no month has taken money (or a waiver or
 * a correction); a late fee or a rule's concession posted on a month since is
 * reversed with it and worked out again on the quarter straight away.
 */
class FeeInstalmentSplitService
{
    public function __construct(
        private readonly FeeLedgerService $ledger,
        private readonly FeeCalculationService $calculator,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * An amount spread over months: rounded to the rupee, the last month
     * takes the rest - 1,000 over three is 333, 333, 334.
     *
     * @return list<float>
     */
    public static function shares(float $amount, int $parts): array
    {
        $parts = max(1, $parts);
        $each = round($amount / $parts);
        $shares = array_fill(0, $parts - 1, (float) $each);
        $shares[] = Money::paise($amount - $each * ($parts - 1));

        return $shares;
    }

    /**
     * The instalments of this student that can be made monthly, for the
     * "from which instalment" list: seq => "Instalment 2 · Jul-Sep".
     *
     * @return array<int, string>
     */
    public function options(AcademicSession $session, Student $student): array
    {
        $options = [];

        foreach ($this->candidates($session, $student, 1)['lines'] as $line) {
            $options[$line['instalment']] ??= __('Instalment :n · :range', ['n' => $line['instalment'], 'range' => $line['range']]);
        }

        ksort($options);

        return $options;
    }

    /**
     * What a split would do, without writing anything: per student, each
     * quarter with its balance and the months it would become, and what was
     * left out and why.
     *
     * @return array{students: list<array{student: Student, lines: list<array<string, mixed>>, skipped: list<string>}>, total: float, lines: int}
     */
    public function preview(AcademicSession $session, Student $student, int $fromSeq, bool $withSiblings): array
    {
        $students = [];
        $total = 0.0;
        $count = 0;

        foreach ($this->studentsFor($session, $student, $withSiblings) as $who) {
            $found = $this->candidates($session, $who, $fromSeq);
            $students[] = ['student' => $who, 'lines' => $found['lines'], 'skipped' => $found['skipped']];
            $total += array_sum(array_column($found['lines'], 'balance'));
            $count += count($found['lines']);
        }

        return ['students' => $students, 'total' => Money::paise($total), 'lines' => $count];
    }

    /**
     * Make it monthly. One FeeInstalmentSplit per student who had anything
     * to split; refused when nobody had.
     *
     * @return list<FeeInstalmentSplit>
     */
    public function split(AcademicSession $session, Student $student, int $fromSeq, bool $withSiblings, string $note): array
    {
        $note = trim($note);

        if ($note === '') {
            throw DomainRefusal::forField('note', __('Say why this parent pays monthly.'));
        }

        if (mb_strlen($note) > 200) {
            throw DomainRefusal::forField('note', __('Keep the note under 200 characters.'));
        }

        $this->refuseClosed($session);

        return DB::transaction(function () use ($session, $student, $fromSeq, $withSiblings, $note) {
            $made = [];
            $skipped = [];
            $now = now();

            foreach ($this->studentsFor($session, $student, $withSiblings) as $who) {
                // Two people pressing Save at once: the second waits here,
                // then finds the quarters already split and splits nothing.
                FeeDemand::query()
                    ->where('student_id', $who->id)
                    ->where('academic_session_id', $session->id)
                    ->where('status', FeeDemand::OPEN)
                    ->lockForUpdate()
                    ->get(['id']);

                // The quarter's concession, as the rules make it today, is
                // posted before its balance is read - so it is inside what
                // moves, and the months owe the net figure.
                $this->calculator->refresh($who, $now, (int) $session->id, fines: false);

                $found = $this->candidates($session, $who, $fromSeq);
                array_push($skipped, ...$found['skipped']);

                if ($found['lines'] === []) {
                    continue;
                }

                $split = FeeInstalmentSplit::create([
                    'school_id' => $who->school_id,
                    'academic_session_id' => $session->id,
                    'student_id' => $who->id,
                    'from_seq' => $fromSeq,
                    'note' => $note,
                    'split_by' => auth()->id(),
                ]);

                foreach ($found['lines'] as $line) {
                    $this->splitLine($line, $split, $now);
                }

                // Concessions only above, so the split moves what the preview
                // showed. Now the months are made, a month already past its
                // date gets its late fee, as the counter charges it (owner,
                // 2026-11-24: every page shows the same figure at once).
                $this->calculator->refresh($who, $now, (int) $session->id);

                $this->activity->log(
                    'fee.split',
                    sprintf(
                        'Made %s monthly for %s from instalment %d: %d bill lines, %s (%s)',
                        implode(', ', array_unique(array_map(fn (array $l) => $l['head'].' '.$l['range'], $found['lines']))),
                        $who->fullName(),
                        $fromSeq,
                        count($found['lines']),
                        Money::rupees(array_sum(array_column($found['lines'], 'balance'))),
                        $note,
                    ),
                    $split,
                );

                $made[] = $split;
            }

            if ($made === []) {
                throw new DomainRefusal($skipped === []
                    ? __('Nothing can be made monthly from that instalment: every instalment from it is paid, monthly already, or charged once.')
                    : __('Nothing was made monthly. :reasons', ['reasons' => implode(' ', $skipped)]));
            }

            return $made;
        });
    }

    /**
     * Put the quarters back. Refused once any month has taken money, a
     * waiver or a correction - cancel that receipt first. A late fee or a
     * rule's concession on a month is reversed with it; the quarter's own
     * comes back straight away.
     */
    public function undo(FeeInstalmentSplit $split, string $reason): FeeInstalmentSplit
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why the quarters are being put back.'));
        }

        if ($split->isUndone()) {
            throw new DomainRefusal(__('These months were already put back to the quarter.'));
        }

        $session = AcademicSession::query()->findOrFail($split->academic_session_id);
        $this->refuseClosed($session);

        return DB::transaction(function () use ($split, $reason, $session) {
            FeeInstalmentSplit::query()->whereKey($split->id)->lockForUpdate()->first();
            $split->refresh();

            if ($split->isUndone()) {
                throw new DomainRefusal(__('These months were already put back to the quarter.'));
            }

            $months = FeeDemand::query()
                ->where('fee_instalment_split_id', $split->id)
                ->where('status', '!=', FeeDemand::CANCELLED)
                ->with('head')
                ->orderBy('due_date')
                ->lockForUpdate()
                ->get();

            foreach ($months as $month) {
                if (! $month->isOpen()) {
                    throw new DomainRefusal(__(':head - :instalment is :status, so the quarter cannot be put back.', ['head' => $month->head?->name, 'instalment' => $month->instalmentLabel(), 'status' => mb_strtolower(str_replace('_', ' ', $month->status))]));
                }

                if ($this->hasTakenSomething($month)) {
                    throw new DomainRefusal(__('Money or a waiver is already recorded on :head - :instalment. Cancel that receipt or reverse it first, or keep paying monthly.', ['head' => $month->head?->name, 'instalment' => $month->instalmentLabel()]));
                }
            }

            foreach ($months as $month) {
                foreach ($month->entries()->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get() as $entry) {
                    $this->ledger->reverse($entry, 'Back to the quarter: '.$reason);
                }

                $month->update(['status' => FeeDemand::CANCELLED]);
            }

            $quarters = FeeDemand::query()->whereIn('id', $months->pluck('split_from_id')->unique()->filter())->lockForUpdate()->get();

            foreach ($quarters as $quarter) {
                $moved = FeeLedgerEntry::query()
                    ->where('fee_demand_id', $quarter->id)
                    ->where('type', FeeLedgerEntry::ADJUSTMENT)
                    ->where('reference_type', FeeInstalmentSplit::LEDGER_REF)
                    ->where('reference_id', $split->id)
                    ->whereDoesntHave('reversedBy')
                    ->get();

                $amount = abs((float) $moved->sum('amount'));

                foreach ($moved as $entry) {
                    $this->ledger->reverse($entry, 'Back to the quarter: '.$reason);
                }

                $quarter->update([
                    'status' => FeeDemand::OPEN,
                    'gross_amount' => Money::paise((float) $quarter->gross_amount + $amount),
                ]);
            }

            $split->update(['undone_at' => now(), 'undone_by' => auth()->id()]);

            $student = Student::query()->find($split->student_id);

            if ($student !== null) {
                // The quarter's late fee comes back now, not at the nightly
                // run (owner, 2026-11-24).
                $this->calculator->refresh($student, now(), (int) $session->id);

                $this->activity->log(
                    'fee.split_undone',
                    sprintf('Put %s back to quarterly (%d monthly bill lines cancelled) - %s', $student->fullName(), $months->count(), $reason),
                    $split,
                );
            }

            return $split->refresh();
        });
    }

    /**
     * The splits of a student that can still be put back, newest first, each
     * with its live months.
     *
     * @return list<array{split: FeeInstalmentSplit, months: list<FeeDemand>, total: float, undoable: bool}>
     */
    public function activeSplits(AcademicSession $session, Student $student): array
    {
        $splits = FeeInstalmentSplit::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $session->id)
            ->whereNull('undone_at')
            ->with('splitBy')
            ->latest('id')
            ->get();

        $out = [];

        foreach ($splits as $split) {
            $months = FeeDemand::query()
                ->where('fee_instalment_split_id', $split->id)
                ->where('status', '!=', FeeDemand::CANCELLED)
                ->with('head')
                ->orderBy('due_date')
                ->orderBy('fee_head_id')
                ->get();

            // Cancelled with its fee assignment: nothing left to put back.
            if ($months->isEmpty()) {
                continue;
            }

            $out[] = [
                'split' => $split,
                'months' => $months->all(),
                'total' => Money::paise((float) $months->sum('gross_amount')),
                'undoable' => ! $session->isClosed() && $months->every(fn (FeeDemand $m) => $m->isOpen() && ! $this->hasTakenSomething($m)),
            ];
        }

        return $out;
    }

    // -------------------------------------------------------------- internal

    /**
     * The quarters of one student from an instalment on that can be split,
     * and why any others were left out.
     *
     * @return array{lines: list<array{demand: FeeDemand, head: string, instalment: int, range: string, due_date: Carbon, balance: float, months: list<array{month: string, due_date: Carbon, amount: float}>}>, skipped: list<string>}
     */
    private function candidates(AcademicSession $session, Student $student, int $fromSeq): array
    {
        $lines = [];
        $skipped = [];

        if ($student->is_rte) {
            return ['lines' => [], 'skipped' => [__(':student is on RTE: the government pays, so nothing is made monthly.', ['student' => $student->fullName()])]];
        }

        $demands = FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $session->id)
            ->where('status', FeeDemand::OPEN)
            ->where('split_part', 0)
            ->whereNotNull('fee_assignment_id')
            ->where('instalment_seq', '>=', $fromSeq)
            ->with(['head', 'assignment.version.structure.plan'])
            ->orderBy('instalment_seq')
            ->orderBy('fee_head_id')
            ->get();

        $now = now();

        foreach ($demands as $demand) {
            // An admission fee, an annual charge: charged once, stays whole.
            if ($demand->head === null || $demand->head->charge_once || $demand->due_date === null) {
                continue;
            }

            $dates = $this->monthDates($demand, $session);

            // Already a month long (a monthly plan): nothing to split.
            if (count($dates) < 2) {
                continue;
            }

            $what = __(':head, instalment :number', ['head' => $demand->head->name, 'number' => $demand->instalment_seq]);

            $fineOwing = Money::paise($this->calculator->postedFine($demand) - $this->calculator->paidSoFar($demand) - $this->calculator->reliefSoFar($demand));

            if ($fineOwing > 0.004) {
                $skipped[] = __(':what: a late fee of :amount is owed on it. Collect or waive it first.', ['what' => $what, 'amount' => Money::rupees($fineOwing)]);

                continue;
            }

            // What the parent still owes on the fee, with the concession as
            // the rules make it today (posted before a real split).
            $owed = Money::paise($demand->balance() + $this->calculator->postedConcession($demand) - $this->calculator->entitledConcession($demand, $now));

            if ($owed <= 0.004) {
                continue;
            }

            if ($owed < count($dates)) {
                $skipped[] = __(':what: only :amount is left, too little to spread over :count months.', ['what' => $what, 'amount' => Money::rupees($owed), 'count' => count($dates)]);

                continue;
            }

            $amounts = self::shares($owed, count($dates));
            $months = [];

            foreach ($dates as $i => $date) {
                $months[] = ['month' => $date->translatedFormat('F'), 'due_date' => $date, 'amount' => $amounts[$i]];
            }

            $first = $dates[0];
            $last = $dates[count($dates) - 1];

            $lines[] = [
                'demand' => $demand,
                'head' => (string) $demand->head->name,
                'instalment' => (int) $demand->instalment_seq,
                'range' => $first->translatedFormat('M').'-'.$last->translatedFormat('M'),
                'due_date' => $demand->due_date,
                'balance' => $owed,
                'months' => $months,
            ];
        }

        return ['lines' => $lines, 'skipped' => $skipped];
    }

    /**
     * One due date per calendar month the instalment covers: from the month
     * it falls due until the month before the next instalment, the last one
     * until the session ends. The first keeps the line's own date; the others
     * fall on the same day of their month (the 31st becomes the 30th in
     * September). Owner 2026-10-13: 10 July -> 10 July, 10 August, 10 September.
     *
     * @return list<Carbon>
     */
    private function monthDates(FeeDemand $demand, AcademicSession $session): array
    {
        $version = $demand->assignment?->version;
        $plan = $version?->structure?->plan;

        // Charged once (an admission fee on a one-time plan) or once a year
        // (annual charges): owed whole, never spread over months. Nor a line
        // the price list pins to one instalment - a once-a-year charge.
        if ($plan === null || $demand->due_date === null || in_array($plan->cycle, [FeePlan::ONE_TIME, FeePlan::ANNUAL, FeePlan::MONTHLY], true)) {
            return [];
        }

        if ($version->lines()->where('fee_head_id', $demand->fee_head_id)->whereNotNull('instalment_seq')->exists()) {
            return [];
        }

        $next = FeePlanInstalment::query()
            ->where('fee_plan_id', $plan->id)
            ->where('academic_session_id', $session->id)
            ->where('seq', (int) $demand->instalment_seq + 1)
            ->value('due_date');

        $start = $demand->due_date->copy()->startOfMonth();
        $end = $next !== null
            ? Carbon::parse($next)->startOfMonth()->subMonthNoOverflow()
            : $session->ends_on->copy()->startOfMonth();

        $day = (int) $demand->due_date->day;
        $dates = [];

        for ($month = $start->copy(); $month->lte($end) && count($dates) < 12; $month->addMonthNoOverflow()) {
            $dates[] = $dates === []
                ? $demand->due_date->copy()
                : $month->copy()->day(min($day, $month->daysInMonth));
        }

        return $dates;
    }

    /**
     * Split one quarter: its balance moved off, a bill line per month.
     *
     * @param  array{demand: FeeDemand, balance: float, months: list<array{month: string, due_date: Carbon, amount: float}>}  $line
     */
    private function splitLine(array $line, FeeInstalmentSplit $split, Carbon $now): void
    {
        $quarter = $line['demand'];
        $moved = $line['balance'];

        $this->ledger->moveToMonths($quarter, $moved, $split, $now);

        // A quarter split before, put back, and split again: its earlier
        // months keep their numbers (the key is assignment, head, instalment
        // and part), so the new ones follow on.
        $after = (int) FeeDemand::query()->where('split_from_id', $quarter->id)->max('split_part');

        $quarter->update([
            'status' => FeeDemand::SPLIT,
            'gross_amount' => Money::paise((float) $quarter->gross_amount - $moved),
        ]);

        foreach ($line['months'] as $i => $month) {
            $demand = FeeDemand::create([
                'school_id' => $quarter->school_id,
                'academic_session_id' => $quarter->academic_session_id,
                'student_id' => $quarter->student_id,
                'fee_assignment_id' => $quarter->fee_assignment_id,
                'fee_head_id' => $quarter->fee_head_id,
                'instalment_seq' => $quarter->instalment_seq,
                'split_part' => $after + $i + 1,
                'split_from_id' => $quarter->id,
                'fee_instalment_split_id' => $split->id,
                'fee_plan_instalment_id' => $quarter->fee_plan_instalment_id,
                'due_date' => $month['due_date']->toDateString(),
                'grace_days' => $quarter->grace_days,
                'gross_amount' => $month['amount'],
                'status' => FeeDemand::OPEN,
            ]);

            $this->ledger->chargeSplitMonth($demand, $month['amount'], $split, $now);
        }
    }

    /** Money, a waiver, a correction, a refund or an RTE move still standing on a month. */
    private function hasTakenSomething(FeeDemand $month): bool
    {
        return $month->entries()
            ->whereIn('type', [FeeLedgerEntry::PAYMENT, FeeLedgerEntry::WAIVER, FeeLedgerEntry::ADJUSTMENT, FeeLedgerEntry::RTE_TRANSFER, FeeLedgerEntry::CARRY_FORWARD, FeeLedgerEntry::REFUND])
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversedBy')
            ->exists();
    }

    /**
     * The student, and with the tick their brothers and sisters enrolled in
     * that session.
     *
     * @return list<Student>
     */
    private function studentsFor(AcademicSession $session, Student $student, bool $withSiblings): array
    {
        $students = [$student];

        if ($withSiblings) {
            foreach ($student->siblings() as $sibling) {
                if ($sibling->enrollments()->where('academic_session_id', $session->id)->exists()) {
                    $students[] = $sibling;
                }
            }
        }

        return $students;
    }

    private function refuseClosed(AcademicSession $session): void
    {
        if ($session->isClosed()) {
            throw new DomainRefusal(__('That session is closed, so its fees cannot be changed.'));
        }
    }
}
