<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\PayrollSetting;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Services\ActivityLogger;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use App\Support\Payroll\Rupees;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Salary cuts from attendance and leave, proposed by the system and decided
 * by the principal (payroll design §5.2 - §5.6, §16.2). Nothing is cut from a
 * salary until a row here says `deduct`.
 *
 * What is proposed, per staff member on the roll that month (clipped to the
 * joining and relieving dates), never on a Sunday or a staff holiday:
 *
 *   - Absent, with no approved leave             1 day   absent
 *   - Marked "leave" with no approved leave       1 day   absent
 *   - Half day, with no approved leave            0.5     half_day
 *   - Approved leave of an unpaid kind (LWP)      1 / 0.5 lwp
 *   - Approved paid leave beyond the year's
 *     balance (allotted + carried in)             the part over  over_balance
 *   - Absent for the other half of a half-day
 *     approved leave                              0.5     absent
 *   - Every N lates (settings lates_per_half_day) 0.5     late, on the Nth late
 *
 * Nothing at all when the payroll setting `attendance_deduction` is off, and
 * nothing for a person whose salary structure (in force at the month end)
 * has it off or is paid by the hour. A day nobody marked is a missing register page, not an absence.
 *
 * Proposing again is safe. A day whose basis is unchanged keeps its row and
 * its decision; a day whose basis changed (absent marked present, a leave
 * cancelled) has its row superseded - kept for the record - and, if it is
 * still a cut, a fresh pending row. A day the principal turned into leave
 * keeps its decision while that leave stands.
 *
 * Once a month's salary is approved (or paid), its proposals and decisions
 * are frozen: the sheet that was paid is what they explain.
 */
class PayrollDeductionService
{
    /** Staff statuses that mean the person is still on the roll. */
    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    /** Reasons the principal may turn into a day (or half day) of paid leave. */
    public const CONVERTIBLE = [PayrollDeduction::REASON_ABSENT, PayrollDeduction::REASON_HALF_DAY];

    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly LeaveService $leave,
        private readonly PayrollSettingsService $settings,
        private readonly SalaryCalculator $calculator,
        private readonly ActivityLogger $activity,
        private readonly SchoolContext $context,
    ) {}

    // ------------------------------------------------------------ proposing

    /**
     * Work out the month's cuts and bring the proposals in line with them.
     *
     * @return int how many fresh pending rows were written
     */
    public function propose(int $year, int $month): int
    {
        [$first, $last] = $this->bounds($year, $month);
        $this->assertOpen($year, $month);

        if (! $this->settings->on($last)->attendance_deduction) {
            return 0;
        }

        // Two clicks of "Refresh" at once must not both insert the same day.
        return Cache::lock("payroll-propose:{$this->schoolKey()}:{$year}-{$month}", 30)->block(15, function () use ($first, $last) {
            $written = 0;
            $superseded = 0;

            DB::transaction(function () use ($first, $last, &$written, &$superseded) {
                $desired = $this->desiredCuts($first, $last);

                $existing = PayrollDeduction::query()->live()
                    ->whereBetween('date', [$first->toDateString(), $last->toDateString()])
                    ->with('leaveRequest')
                    ->lockForUpdate()
                    ->get();

                $now = now();

                foreach ($existing as $row) {
                    $key = $row->staff_id.'|'.$row->date->toDateString().'|'.$row->reason;
                    $want = $desired[$key] ?? null;

                    if ($row->status === PayrollDeduction::STATUS_CONVERT) {
                        // Turned into leave, and the leave still stands: the
                        // cut is gone because of the decision, not despite it.
                        // Once that leave is cancelled the decision is void.
                        if ($row->leaveRequest?->isApproved()) {
                            unset($desired[$key]);

                            continue;
                        }
                    } elseif ($want !== null && Rupees::cmp($want, $row->days) === 0) {
                        unset($desired[$key]);

                        continue;
                    }

                    $row->update(['superseded_at' => $now]);
                    $superseded++;
                }

                foreach ($desired as $key => $days) {
                    [$staffId, $date, $reason] = explode('|', $key);

                    PayrollDeduction::create([
                        'staff_id' => (int) $staffId,
                        'date' => $date,
                        'reason' => $reason,
                        'days' => $days,
                        'status' => PayrollDeduction::STATUS_PENDING,
                    ]);
                    $written++;
                }
            });

            if ($written > 0 || $superseded > 0) {
                $this->activity->log('payroll.deductions_proposed', sprintf(
                    'Proposed salary deductions for %s: %d new, %d replaced',
                    $first->format('F Y'), $written, $superseded,
                ));
            }

            return $written;
        });
    }

    /**
     * Every cut the register and the leave book call for in the range, as
     * "staff_id|Y-m-d|reason" => days ("1.0", "0.5").
     *
     * @return array<string, string>
     */
    private function desiredCuts(CarbonImmutable $first, CarbonImmutable $last): array
    {
        $settings = $this->settings->on($last);
        $latesPerHalfDay = (int) ($settings->lates_per_half_day ?? 0);
        $holidays = $this->attendance->holidaysBetween($first, $last, Holiday::APPLIES_STAFF);

        $people = Staff::query()
            ->where(fn ($q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $last->toDateString()))
            ->where(fn ($q) => $q->whereIn('status', self::ON_ROLL)->orWhereDate('left_on', '>=', $first->toDateString()))
            ->get();

        if ($people->isEmpty()) {
            return [];
        }

        $ids = $people->pluck('id');

        $structures = $this->structuresOn($ids->all(), $last);

        $marks = StaffAttendance::query()
            ->whereIn('staff_id', $ids)
            ->whereBetween('date', [$first->toDateString(), $last->toDateString()])
            ->get(['staff_id', 'date', 'status'])
            ->groupBy('staff_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn (StaffAttendance $a) => [CarbonImmutable::parse($a->date)->toDateString() => $a->status]));

        $leaves = LeaveRequest::query()
            ->approved()
            ->whereIn('staff_id', $ids)
            ->whereDate('from_date', '<=', $last->toDateString())
            ->whereDate('to_date', '>=', $first->toDateString())
            ->with(['leaveType' => fn ($q) => $q->withTrashed()])
            ->get();

        $leaveOn = $this->leaveDays($leaves);
        $over = $this->overBalance($leaves, $last);

        $cuts = [];

        foreach ($people as $person) {
            $structure = $structures[$person->id] ?? null;

            // Off for this person, or paid by the hour: an hourly line is
            // never cut for days (§17 Phase 2A), so a proposal would only
            // ask the principal to decide something that changes nothing.
            if ($structure !== null && (! $structure->attendance_deduction || $structure->isHourly())) {
                continue;
            }

            $from = $person->joined_on ? CarbonImmutable::parse($person->joined_on)->max($first) : $first;
            $to = $person->left_on ? CarbonImmutable::parse($person->left_on)->min($last) : $last;
            $lates = 0;

            for ($day = $from->startOfDay(); $day->lte($to); $day = $day->addDay()) {
                $date = $day->toDateString();

                if ($day->isSunday() || isset($holidays[$date])) {
                    continue;
                }

                $mark = $marks->get($person->id)?->get($date);
                $leave = $leaveOn[$person->id][$date] ?? null;
                $key = fn (string $reason) => $person->id.'|'.$date.'|'.$reason;

                if ($leave !== null) {
                    $portion = $leave->half_day ? '0.5' : '1.0';

                    if (! $leave->leaveType?->is_paid) {
                        $cuts[$key(PayrollDeduction::REASON_LWP)] = $portion;
                    } elseif (isset($over[$leave->id][$date])) {
                        $cuts[$key(PayrollDeduction::REASON_OVER_BALANCE)] = $over[$leave->id][$date];
                    }

                    // Half a day on leave, and absent for the other half.
                    if ($leave->half_day && $mark === Status::ABSENT) {
                        $cuts[$key(PayrollDeduction::REASON_ABSENT)] = '0.5';
                    }

                    continue;
                }

                switch ($mark) {
                    case Status::ABSENT:
                    case Status::LEAVE:
                        // "Leave" on the register with no approved leave behind it.
                        $cuts[$key(PayrollDeduction::REASON_ABSENT)] = '1.0';
                        break;
                    case Status::HALF_DAY:
                        $cuts[$key(PayrollDeduction::REASON_HALF_DAY)] = '0.5';
                        break;
                    case Status::LATE:
                        $lates++;

                        if ($latesPerHalfDay > 0 && $lates % $latesPerHalfDay === 0) {
                            $cuts[$key(PayrollDeduction::REASON_LATE)] = '0.5';
                        }
                        break;
                }
            }
        }

        return $cuts;
    }

    /**
     * Each approved leave's open days, by staff and date.
     *
     * @param  Collection<int, LeaveRequest>  $leaves
     * @return array<int, array<string, LeaveRequest>>
     */
    private function leaveDays(Collection $leaves): array
    {
        $on = [];

        foreach ($leaves as $leave) {
            foreach ($this->leave->daysOf($leave) as $day) {
                $on[$leave->staff_id][$day->toDateString()] = $leave;
            }
        }

        return $on;
    }

    /**
     * The part of each paid, limited leave day that lies beyond the year's
     * balance: leave id => [Y-m-d => days over]. The balance is spent in date
     * order across the session, so the last days taken are the ones over.
     *
     * @param  Collection<int, LeaveRequest>  $monthLeaves
     * @return array<int, array<string, string>>
     */
    private function overBalance(Collection $monthLeaves, CarbonImmutable $last): array
    {
        $over = [];

        $pairs = $monthLeaves
            ->filter(fn (LeaveRequest $l) => $l->leaveType?->is_paid && ! $l->leaveType->isUnlimited())
            ->map(fn (LeaveRequest $l) => [$l->staff_id, $l->leave_type_id])
            ->unique(fn (array $p) => $p[0].'-'.$p[1]);

        foreach ($pairs as [$staffId, $typeId]) {
            $balance = LeaveBalance::query()->where('staff_id', $staffId)->where('leave_type_id', $typeId)->first();
            $left = Rupees::of($balance ? (string) $balance->total() : '0');

            $taken = LeaveRequest::query()
                ->approved()
                ->where('staff_id', $staffId)
                ->where('leave_type_id', $typeId)
                ->whereDate('from_date', '<=', $last->toDateString())
                ->orderBy('from_date')->orderBy('id')
                ->get();

            foreach ($taken as $leave) {
                $portion = $leave->half_day ? '0.5' : '1';

                foreach ($this->leave->daysOf($leave) as $day) {
                    $cut = Rupees::max('0', Rupees::sub($portion, Rupees::max('0', $left)));
                    $left = Rupees::sub($left, $portion);

                    if (Rupees::cmp($cut, '0') > 0) {
                        $over[$leave->id][$day->toDateString()] = bcadd($cut, '0', 1);
                    }
                }
            }
        }

        return $over;
    }

    /**
     * The salary structure in force on a day, per staff id.
     *
     * @param  list<int>  $staffIds
     * @return array<int, StaffSalaryStructure>
     */
    private function structuresOn(array $staffIds, CarbonInterface $on): array
    {
        return StaffSalaryStructure::query()
            ->whereIn('staff_id', $staffIds)
            ->whereDate('effective_from', '<=', $on->toDateString())
            ->orderBy('effective_from')
            ->get()
            ->keyBy('staff_id') // later versions overwrite earlier ones
            ->all();
    }

    // ------------------------------------------------------------ reading

    /**
     * The month's live proposals, staff by staff and day by day.
     *
     * @return Collection<int, PayrollDeduction>
     */
    public function forMonth(int $year, int $month, ?int $staffId = null, ?string $status = null): Collection
    {
        return $this->monthQuery($year, $month, $staffId, $status)->get();
    }

    /** The same, a page at a time, for the screen. */
    public function pageForMonth(int $year, int $month, ?int $staffId = null, ?string $status = null, int $perPage = 50): LengthAwarePaginator
    {
        return $this->monthQuery($year, $month, $staffId, $status)->paginate($perPage);
    }

    /**
     * Days and rows by status for the month: status => [rows, days].
     *
     * @return array<string, array{rows: int, days: string}>
     */
    public function monthSummary(int $year, int $month, ?int $staffId = null): array
    {
        [$first, $last] = $this->bounds($year, $month);

        $rows = PayrollDeduction::query()->live()
            ->whereBetween('date', [$first->toDateString(), $last->toDateString()])
            ->when($staffId, fn ($q) => $q->where('staff_id', $staffId))
            ->selectRaw('status, count(*) as n, sum(days) as days')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $summary = [];

        foreach (PayrollDeduction::STATUSES as $status) {
            $row = $rows->get($status);
            $summary[$status] = ['rows' => (int) ($row->n ?? 0), 'days' => bcadd((string) ($row->days ?? '0'), '0', 1)];
        }

        return $summary;
    }

    /** Days the principal approved for cutting in the range (live rows only). */
    public function approvedDays(Staff $staff, CarbonInterface|string $from, CarbonInterface|string $to): string
    {
        return $this->daysWith($staff, $from, $to, PayrollDeduction::STATUS_DEDUCT);
    }

    /** Days still waiting on the principal in the range - shown, never cut. */
    public function pendingDays(Staff $staff, CarbonInterface|string $from, CarbonInterface|string $to): string
    {
        return $this->daysWith($staff, $from, $to, PayrollDeduction::STATUS_PENDING);
    }

    /** Whether the month's salary is approved or paid, so nothing here may change. */
    public function isLocked(int $year, int $month): bool
    {
        return PayrollRun::query()
            ->where('year', $year)
            ->where('month', $month)
            ->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])
            ->exists();
    }

    // ------------------------------------------------------------ deciding

    /**
     * The principal's decision on one proposed day.
     *
     *   deduct   cut it
     *   waive    forgive it - $note (the reason) is required
     *   convert  make the day (or half day) paid leave of $leaveTypeId: an
     *            approved leave is written through LeaveService, so the
     *            balance drops and the register says leave. Refused when
     *            the balance does not cover it.
     *
     * A day already turned into leave is not decided again here: cancel the
     * leave on the Leave screen and the day comes back as a fresh proposal.
     */
    public function decide(PayrollDeduction $deduction, string $status, ?string $note = null, ?int $leaveTypeId = null): PayrollDeduction
    {
        if (! in_array($status, [PayrollDeduction::STATUS_DEDUCT, PayrollDeduction::STATUS_WAIVE, PayrollDeduction::STATUS_CONVERT], true)) {
            throw new InvalidArgumentException("Unknown deduction decision [{$status}].");
        }

        $note = trim((string) $note);

        return DB::transaction(function () use ($deduction, $status, $note, $leaveTypeId) {
            /** @var PayrollDeduction $row */
            $row = PayrollDeduction::query()->lockForUpdate()->findOrFail($deduction->id);

            if ($row->superseded_at !== null) {
                throw new DomainRefusal(__('The register for this day changed after it was proposed. Refresh the proposals and decide the new one.'));
            }

            $this->assertOpen($row->date->year, $row->date->month);

            if ($row->status === PayrollDeduction::STATUS_CONVERT) {
                throw new DomainRefusal(__('This day was made leave. To undo it, cancel that leave on the Leave screen; the day then comes back for a decision.'));
            }

            if ($status === PayrollDeduction::STATUS_WAIVE && $note === '') {
                throw DomainRefusal::forField('note', __('Say why the day is forgiven — it stays on the record.'));
            }

            $before = $row->status;
            $attributes = [
                'status' => $status,
                'decision_note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                'decided_by' => auth()->id(),
                'decided_at' => now(),
                'leave_type_id' => null,
                'leave_request_id' => null,
            ];

            if ($status === PayrollDeduction::STATUS_CONVERT) {
                $leave = $this->convertToLeave($row, $leaveTypeId, $note);
                $attributes['leave_type_id'] = $leave->leave_type_id;
                $attributes['leave_request_id'] = $leave->id;
            }

            $row->update($attributes);
            $row->load(['staff', 'leaveType']);

            $this->activity->log('payroll.deduction_decided', sprintf(
                '%s: %s on %s (%s day) - %s%s',
                $row->staff?->fullName() ?? 'Staff #'.$row->staff_id,
                $row->reason,
                $row->date->format('d/m/Y'),
                $row->days,
                $status === PayrollDeduction::STATUS_CONVERT ? 'made '.($row->leaveType->name ?? 'leave') : $status,
                $note !== '' ? ': '.$note : '',
            ), $row, ['status' => ['from' => $before, 'to' => $status]]);

            return $row;
        });
    }

    /**
     * Cut every pending day of the month (one person's, when given).
     *
     * @return int how many days were decided
     */
    public function decideAll(int $year, int $month, ?int $staffId = null, ?string $note = null): int
    {
        [$first, $last] = $this->bounds($year, $month);
        $this->assertOpen($year, $month);
        $note = trim((string) $note);

        return DB::transaction(function () use ($first, $last, $staffId, $note) {
            $rows = PayrollDeduction::query()->live()
                ->where('status', PayrollDeduction::STATUS_PENDING)
                ->whereBetween('date', [$first->toDateString(), $last->toDateString()])
                ->when($staffId, fn ($q) => $q->where('staff_id', $staffId))
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                return 0;
            }

            PayrollDeduction::query()->whereKey($rows->modelKeys())->update([
                'status' => PayrollDeduction::STATUS_DEDUCT,
                'decision_note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                'decided_by' => auth()->id(),
                'decided_at' => now(),
            ]);

            $this->activity->log('payroll.deductions_approved_all', sprintf(
                'Approved all %d pending salary deductions for %s (%s days)%s',
                $rows->count(),
                $first->format('F Y'),
                bcadd(Rupees::add(...$rows->pluck('days')->all()), '0', 1),
                $staffId ? ' for staff #'.$staffId : '',
            ));

            return $rows->count();
        });
    }

    // ------------------------------------------------------------ estimates

    /**
     * Roughly what each row would take off the salary, for the screen: the
     * earned gross with the day(s) cut, against the full month. An estimate -
     * the sheet is what decides - and null when the person has no salary
     * structure yet.
     *
     * @param  iterable<PayrollDeduction>  $rows
     * @return array<int, string|null> deduction id => rupees ("1000.00")
     */
    public function estimates(iterable $rows): array
    {
        $cache = [];
        $amounts = [];

        foreach ($rows as $row) {
            $date = CarbonImmutable::parse($row->date);
            $monthEnd = $date->endOfMonth()->startOfDay();
            $structure = $this->structuresOn([$row->staff_id], $monthEnd)[$row->staff_id] ?? null;

            if ($structure === null) {
                $amounts[$row->id] = null;

                continue;
            }

            $key = $structure->id.'|'.$monthEnd->format('Y-m').'|'.$row->days;
            $amounts[$row->id] = $cache[$key] ??= $this->estimate($structure, $monthEnd, (string) $row->days);
        }

        return $amounts;
    }

    /** The cut for $days days of one structure's month, or null when it cannot be worked out. */
    public function estimate(StaffSalaryStructure $structure, CarbonImmutable $monthEnd, string $days): ?string
    {
        try {
            $settings = $this->settings->on($monthEnd);
            $basis = $this->daysInMonth($settings, $monthEnd);
            $ratio = bcsub('1', bcdiv(Rupees::of($days), (string) $basis, 6), 6);

            if (bccomp($ratio, '0', 6) < 0) {
                $ratio = '0';
            }

            $full = $this->calculator->compute($structure, $settings, '1', [], $monthEnd);
            $cut = $this->calculator->compute($structure, $settings, $ratio, [], $monthEnd);

            return Rupees::money(Rupees::sub($full['gross_earned'], $cut['gross_earned']));
        } catch (Throwable) {
            return null;
        }
    }

    /** "Days in the month" as the settings count them (§5.1). */
    public function daysInMonth(PayrollSetting $settings, CarbonInterface $anyDay): int
    {
        $first = CarbonImmutable::parse($anyDay)->startOfMonth();
        $last = $first->endOfMonth()->startOfDay();

        return match ($settings->day_basis) {
            PayrollSetting::DAY_BASIS_FIXED_30 => 30,
            PayrollSetting::DAY_BASIS_WORKING => $this->workingDays($first, $last),
            default => $first->daysInMonth,
        };
    }

    // ------------------------------------------------------------ internals

    /** Converting: an approved leave of a paid kind for the day, through LeaveService. */
    private function convertToLeave(PayrollDeduction $row, ?int $leaveTypeId, string $note): LeaveRequest
    {
        if (! in_array($row->reason, self::CONVERTIBLE, true)) {
            throw new DomainRefusal(__('Only an absent day or a half day can be made leave. This one is already leave - change that leave on the Leave screen.'));
        }

        $type = $leaveTypeId ? LeaveType::query()->find($leaveTypeId) : null;

        if ($type === null) {
            throw DomainRefusal::forField('leave_type_id', __('Choose the kind of leave to count the day as.'));
        }

        if (! $type->is_paid) {
            throw DomainRefusal::forField('leave_type_id', __(':name is unpaid — making the day :name would still cut the salary. Choose a paid kind of leave.', ['name' => $type->name]));
        }

        $half = Rupees::cmp($row->days, '1') < 0;

        // apply() and approve() keep every leave rule: the day must be open,
        // free of another leave, and within what is left of the balance.
        $request = $this->leave->apply([
            'staff_id' => $row->staff_id,
            'leave_type_id' => $type->id,
            'from_date' => $row->date->toDateString(),
            'to_date' => $row->date->toDateString(),
            'half_day' => $half ? LeaveRequest::HALVES[0] : null,
            'reason' => $note !== '' ? $note : __('Made leave from a salary deduction'),
        ], auth()->id());

        return $this->leave->approve($request, auth()->id(), __('Made leave from a salary deduction'));
    }

    private function daysWith(Staff $staff, CarbonInterface|string $from, CarbonInterface|string $to, string $status): string
    {
        $sum = PayrollDeduction::query()->live()
            ->where('staff_id', $staff->id)
            ->where('status', $status)
            ->whereBetween('date', [CarbonImmutable::parse($from)->toDateString(), CarbonImmutable::parse($to)->toDateString()])
            ->sum('days');

        return bcadd((string) $sum, '0', 1);
    }

    /** @return Builder<PayrollDeduction> */
    private function monthQuery(int $year, int $month, ?int $staffId, ?string $status): Builder
    {
        [$first, $last] = $this->bounds($year, $month);

        return PayrollDeduction::query()->live()
            ->whereBetween('payroll_deductions.date', [$first->toDateString(), $last->toDateString()])
            ->when($staffId, fn ($q) => $q->where('payroll_deductions.staff_id', $staffId))
            ->when($status && in_array($status, PayrollDeduction::STATUSES, true), fn ($q) => $q->where('payroll_deductions.status', $status))
            ->join('staff', 'staff.id', '=', 'payroll_deductions.staff_id')
            ->orderBy('staff.first_name')->orderBy('staff.last_name')
            ->orderBy('payroll_deductions.staff_id')
            ->orderBy('payroll_deductions.date')
            ->orderBy('payroll_deductions.reason')
            ->select('payroll_deductions.*')
            ->with(['staff', 'leaveType' => fn ($q) => $q->withTrashed(), 'decider']);
    }

    /** Working days of a month for the "working days" basis: Sundays and staff holidays out. */
    private function workingDays(CarbonImmutable $first, CarbonImmutable $last): int
    {
        $holidays = $this->attendance->holidaysBetween($first, $last, Holiday::APPLIES_STAFF);
        $days = 0;

        for ($day = $first; $day->lte($last); $day = $day->addDay()) {
            if (! $day->isSunday() && ! isset($holidays[$day->toDateString()])) {
                $days++;
            }
        }

        return max(1, $days);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function bounds(int $year, int $month): array
    {
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            throw new InvalidArgumentException("Not a payroll month: {$year}-{$month}.");
        }

        $first = CarbonImmutable::create($year, $month, 1)->startOfDay();

        return [$first, $first->endOfMonth()->startOfDay()];
    }

    private function assertOpen(int $year, int $month): void
    {
        if ($this->isLocked($year, $month)) {
            throw new DomainRefusal(__('The salary for :month is already approved, so its deductions cannot change. Reverse the salary sheet first.', [
                'month' => CarbonImmutable::create($year, $month, 1)->translatedFormat('F Y'),
            ]));
        }
    }

    private function schoolKey(): string
    {
        return (string) ($this->context->schoolId() ?? 0);
    }
}
