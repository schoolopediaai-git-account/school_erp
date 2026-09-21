<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\LeaveApplied;
use App\Notifications\LeaveDecided;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Staff leave: the kinds the school gives, what each person has left, and
 * every application from asking to approving (M17-02, M17-03).
 *
 * The one writer (G-3), and the only place these rules live:
 *
 *   - leave counts the days the school was open. A Sunday or a declared
 *     holiday inside a leave is not leave;
 *   - two leaves cannot cover the same day for one person, whether the
 *     other is waiting or already approved;
 *   - a kind of leave with a yearly limit cannot be overdrawn - the check
 *     runs when applying and again when approving, because the days may
 *     have gone to somebody else's request in between;
 *   - days taken are never stored. They are the sum of approved requests,
 *     so a cancelled leave gives its days back by itself.
 *
 * Approving also writes the register: every day of the leave that has
 * already happened is marked as leave, through AttendanceService, and the
 * marking screen defaults anyone on approved leave to leave for the days
 * still to come.
 */
class LeaveService
{
    /**
     * Roles that may approve leave. A role list rather than a Gate because
     * the abilities (ADR-004) are not wired yet; when they are, this becomes
     * `Gate::allows('leave.approve')` and nothing else changes.
     */
    private const APPROVER_ROLES = ['super_admin', 'admin', 'principal', 'vice_principal'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AttendanceService $attendance,
    ) {}

    // -------------------------------------------------------------- types

    /** @param  array<string, mixed>  $data */
    public function saveType(array $data, ?LeaveType $type = null): LeaveType
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $name = trim((string) ($data['name'] ?? ''));

        if ($code === '' || $name === '') {
            throw new DomainRefusal(__('A kind of leave needs a short code and a name.'));
        }

        if (LeaveType::query()->where('code', $code)->when($type, fn ($q) => $q->whereKeyNot($type->id))->exists()) {
            throw new DomainRefusal(__('There is already a kind of leave with the code :code.', ['code' => $code]));
        }

        $days = $data['days_per_year'] ?? null;

        $attributes = [
            'code' => $code,
            'name' => $name,
            // Blank means as much as is approved - leave without pay.
            'days_per_year' => ($days === '' || $days === null) ? null : max(0, (float) $days),
            'is_paid' => (bool) ($data['is_paid'] ?? true),
            'half_day_allowed' => (bool) ($data['half_day_allowed'] ?? true),
            'carries_forward' => (bool) ($data['carries_forward'] ?? false),
            'document_after_days' => ($data['document_after_days'] ?? '') === '' ? null : max(1, (int) $data['document_after_days']),
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if ($type) {
            $type->update($attributes);

            return $type->fresh();
        }

        return LeaveType::create($attributes + ['sort_order' => (LeaveType::max('sort_order') ?? 0) + 10]);
    }

    public function deleteType(LeaveType $type): void
    {
        if (LeaveRequest::query()->where('leave_type_id', $type->id)->exists()) {
            throw new DomainRefusal(__('People have taken :name. Make it inactive instead of removing it.', ['name' => $type->name]));
        }

        DB::transaction(function () use ($type) {
            LeaveBalance::query()->where('leave_type_id', $type->id)->delete();
            $type->delete();
        });
    }

    // ---------------------------------------------------------- allotment

    /** Give one person their year of one kind of leave. */
    public function allot(Staff $staff, LeaveType $type, float $days, float $carriedIn = 0): LeaveBalance
    {
        return LeaveBalance::query()->updateOrCreate([
            'academic_session_id' => $this->context->sessionId(),
            'staff_id' => $staff->id,
            'leave_type_id' => $type->id,
        ], [
            'allotted' => max(0, $days),
            'carried_in' => max(0, $carriedIn),
        ]);
    }

    /**
     * Give everybody on the roll the year's leave, as each kind says. Only
     * fills what is missing, so it is safe to run twice.
     *
     * @return int how many balances were written
     */
    public function allotYear(): int
    {
        $types = LeaveType::query()->active()->whereNotNull('days_per_year')->get();
        $written = 0;

        foreach ($this->staffOnRoll() as $staff) {
            foreach ($types as $type) {
                $exists = LeaveBalance::query()
                    ->where('academic_session_id', $this->context->sessionId())
                    ->where('staff_id', $staff->id)
                    ->where('leave_type_id', $type->id)
                    ->exists();

                if ($exists) {
                    continue;
                }

                $this->allot($staff, $type, (float) $type->days_per_year);
                $written++;
            }
        }

        return $written;
    }

    /**
     * One person's leave, kind by kind: given, taken, left.
     *
     * @return Collection<int, array{type: LeaveType, allotted: float, carried_in: float, total: float, used: float, left: ?float, pending: float}>
     */
    public function balances(Staff $staff): Collection
    {
        $balances = LeaveBalance::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('staff_id', $staff->id)
            ->get()
            ->keyBy('leave_type_id');

        $used = $this->usedByType($staff, LeaveRequest::APPROVED);
        $waiting = $this->usedByType($staff, LeaveRequest::PENDING);

        return LeaveType::query()->active()->ordered()->get()->map(function (LeaveType $type) use ($balances, $used, $waiting) {
            $balance = $balances->get($type->id);
            $total = $balance ? $balance->total() : ($type->isUnlimited() ? 0.0 : 0.0);

            return [
                'type' => $type,
                'allotted' => (float) ($balance->allotted ?? 0),
                'carried_in' => (float) ($balance->carried_in ?? 0),
                'total' => $total,
                'used' => (float) ($used[$type->id] ?? 0),
                // Unlimited leave has no "left" to speak of.
                'left' => $type->isUnlimited() ? null : round($total - (float) ($used[$type->id] ?? 0), 1),
                'pending' => (float) ($waiting[$type->id] ?? 0),
            ];
        });
    }

    /** Days of one kind this person has taken (approved) this session. */
    public function used(Staff $staff, LeaveType $type): float
    {
        return (float) ($this->usedByType($staff, LeaveRequest::APPROVED)[$type->id] ?? 0);
    }

    /** @return array<int, float> leave type id => days */
    private function usedByType(Staff $staff, string $status): array
    {
        return LeaveRequest::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('staff_id', $staff->id)
            ->where('status', $status)
            ->selectRaw('leave_type_id, sum(days) as days')
            ->groupBy('leave_type_id')
            ->pluck('days', 'leave_type_id')
            ->map(fn ($days) => (float) $days)
            ->all();
    }

    // ----------------------------------------------------------- applying

    /**
     * The days a leave actually costs: the days the school is open between
     * the two dates, counting a half day as half.
     */
    public function workingDays(CarbonInterface $from, CarbonInterface $to, ?string $half = null): float
    {
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = CarbonImmutable::parse($to)->startOfDay();
        $days = 0.0;

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            if ($this->attendance->closedReason($day) === null) {
                $days++;
            }
        }

        return $half && $days === 1.0 ? 0.5 : $days;
    }

    /** The open days of a leave, one by one. @return list<CarbonImmutable> */
    public function daysOf(LeaveRequest $request): array
    {
        $days = [];

        for ($day = CarbonImmutable::parse($request->from_date); $day->lte($request->to_date); $day = $day->addDay()) {
            if ($this->attendance->closedReason($day) === null) {
                $days[] = $day;
            }
        }

        return $days;
    }

    /**
     * Apply for leave.
     *
     * @param  array{staff_id: int, leave_type_id: int, from_date: string, to_date: string, half_day?: ?string, reason?: ?string}  $data
     */
    public function apply(array $data, ?int $userId = null): LeaveRequest
    {
        $staff = Staff::findOrFail($data['staff_id']);
        $type = LeaveType::findOrFail($data['leave_type_id']);
        $from = CarbonImmutable::parse($data['from_date'])->startOfDay();
        $to = CarbonImmutable::parse($data['to_date'] ?: $data['from_date'])->startOfDay();
        $half = in_array($data['half_day'] ?? null, LeaveRequest::HALVES, true) ? $data['half_day'] : null;

        if (! in_array($staff->status, ['ACTIVE', 'ON_LEAVE'], true)) {
            throw new DomainRefusal(__(':name is not on the roll.', ['name' => $staff->fullName()]));
        }

        if (! $type->is_active) {
            throw new DomainRefusal(__(':name is not given any more.', ['name' => $type->name]));
        }

        if ($to->lt($from)) {
            throw new DomainRefusal(__('The last day cannot be before the first.'));
        }

        if ($half && ! $from->isSameDay($to)) {
            throw new DomainRefusal(__('A half day is one day only.'));
        }

        if ($half && ! $type->half_day_allowed) {
            throw new DomainRefusal(__(':name cannot be taken as a half day.', ['name' => $type->name]));
        }

        $session = $this->context->session();

        if ($session && ($from->lt($session->starts_on) || $to->gt($session->ends_on))) {
            throw new DomainRefusal(__('Those dates are outside this session.'));
        }

        $days = $this->workingDays($from, $to, $half);

        if ($days <= 0) {
            throw new DomainRefusal(__('The school is shut on those days, so there is no leave to take.'));
        }

        $this->assertFree($staff, $from, $to);
        $this->assertWithinBalance($staff, $type, $days);

        $request = LeaveRequest::create([
            'staff_id' => $staff->id,
            'leave_type_id' => $type->id,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'half_day' => $half,
            'days' => $days,
            'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
            'status' => LeaveRequest::PENDING,
            'applied_by' => $userId,
        ]);

        Notification::send($this->approvers($userId), new LeaveApplied($request));

        return $request;
    }

    /**
     * Who may decide a leave, and so who hears about a new one: the heads of
     * the school and the office, never the person who just applied.
     *
     * A notice is addressed to a user, not to a role, so it survives somebody
     * changing post. Somebody with no login simply gets nothing - staff
     * accounts arrive with M15.
     *
     * @return Collection<int, User>
     */
    public function approvers(?int $except = null): Collection
    {
        return User::query()
            ->whereHas('role', fn ($q) => $q->whereIn('code', self::APPROVER_ROLES))
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->get();
    }

    /** Tell the person who asked what became of it, if they have a login. */
    private function tellApplicant(LeaveRequest $request): void
    {
        $user = $request->staff?->user;

        if ($user) {
            $user->notify(new LeaveDecided($request));
        }
    }

    public function approve(LeaveRequest $request, ?int $userId = null, ?string $note = null): LeaveRequest
    {
        if (! $request->isPending()) {
            throw new DomainRefusal(__('Only a waiting application can be approved.'));
        }

        // The days may have gone elsewhere while this one waited.
        $this->assertFree($request->staff, $request->from_date, $request->to_date, $request->id);
        $this->assertWithinBalance($request->staff, $request->leaveType, (float) $request->days);

        return DB::transaction(function () use ($request, $userId, $note) {
            $request->update([
                'status' => LeaveRequest::APPROVED,
                'decided_by' => $userId,
                'decided_at' => now(),
                'decision_note' => trim((string) $note) ?: null,
            ]);

            $this->writeRegister($request, $userId);

            $this->tellApplicant($request->fresh());

            return $request->fresh();
        });
    }

    public function reject(LeaveRequest $request, ?int $userId = null, ?string $note = null): LeaveRequest
    {
        if (! $request->isPending()) {
            throw new DomainRefusal(__('Only a waiting application can be refused.'));
        }

        $request->update([
            'status' => LeaveRequest::REJECTED,
            'decided_by' => $userId,
            'decided_at' => now(),
            'decision_note' => trim((string) $note) ?: null,
        ]);

        $this->tellApplicant($request->fresh());

        return $request->fresh();
    }

    /**
     * Take an application back. A leave that has already started keeps the
     * days it has run - the register for those days stays as it is.
     */
    public function cancel(LeaveRequest $request, ?int $userId = null): LeaveRequest
    {
        if (in_array($request->status, [LeaveRequest::REJECTED, LeaveRequest::CANCELLED], true)) {
            throw new DomainRefusal(__('This application is already closed.'));
        }

        $request->update([
            'status' => LeaveRequest::CANCELLED,
            'decided_by' => $userId,
            'decided_at' => now(),
        ]);

        // Only worth saying when somebody else took it back for them.
        if ($userId !== $request->applied_by) {
            $this->tellApplicant($request->fresh());
        }

        return $request->fresh();
    }

    /** Mark the days that have already happened as leave in the register. */
    private function writeRegister(LeaveRequest $request, ?int $userId): void
    {
        foreach ($this->daysOf($request) as $day) {
            if ($day->gt(CarbonImmutable::today())) {
                continue;
            }

            $this->attendance->markStaffDay(
                $request->staff,
                $day,
                $request->half_day ? AttendanceStatus::HALF_DAY : AttendanceStatus::LEAVE,
                __(':type — approved leave', ['type' => $request->leaveType->name]),
                $userId,
            );
        }
    }

    private function assertFree(Staff $staff, CarbonInterface $from, CarbonInterface $to, ?int $ignore = null): void
    {
        $clash = LeaveRequest::query()
            ->where('staff_id', $staff->id)
            ->whereIn('status', [LeaveRequest::PENDING, LeaveRequest::APPROVED])
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore))
            ->whereDate('from_date', '<=', CarbonImmutable::parse($to)->toDateString())
            ->whereDate('to_date', '>=', CarbonImmutable::parse($from)->toDateString())
            ->with('leaveType')
            ->first();

        if ($clash) {
            throw new DomainRefusal(__(':name already has :type on :dates.', [
                'name' => $staff->fullName(),
                'type' => $clash->leaveType?->name ?? __('leave'),
                'dates' => $clash->dateLabel(),
            ]));
        }
    }

    private function assertWithinBalance(Staff $staff, LeaveType $type, float $days): void
    {
        if ($type->isUnlimited()) {
            return;
        }

        $balance = collect($this->balances($staff))->first(fn ($row) => $row['type']->id === $type->id);
        $left = $balance['left'] ?? 0;

        if ($days > $left) {
            throw new DomainRefusal(trans_choice(
                '{0}:name has no :type left.|{1}:name has 1 day of :type left, and this asks for :days.|[2,*]:name has :left days of :type left, and this asks for :days.',
                (int) floor(max(0, $left)),
                ['name' => $staff->fullName(), 'type' => $type->name, 'left' => rtrim(rtrim(number_format($left, 1), '0'), '.'), 'days' => rtrim(rtrim(number_format($days, 1), '0'), '.')],
            ));
        }
    }

    // ------------------------------------------------------------ reading

    /**
     * Who is on approved leave on a day: staff id => the request. What the
     * staff register reads to default somebody to leave.
     *
     * @return array<int, LeaveRequest>
     */
    public function onLeaveOn(CarbonInterface $date): array
    {
        return LeaveRequest::query()
            ->approved()
            ->covering(CarbonImmutable::parse($date)->toDateString())
            ->with('leaveType')
            ->get()
            ->keyBy('staff_id')
            ->all();
    }

    /**
     * Applications, newest first, for the queue.
     *
     * @param  string  $status  one of the statuses, or "ALL"
     * @return Collection<int, LeaveRequest>
     */
    public function requests(string $status = LeaveRequest::PENDING, ?int $staffId = null): Collection
    {
        return LeaveRequest::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->when($status !== 'ALL', fn ($q) => $q->where('status', $status))
            ->when($staffId, fn ($q) => $q->where('staff_id', $staffId))
            ->with(['staff', 'leaveType', 'decidedBy'])
            ->orderByRaw("field(status, 'PENDING', 'APPROVED', 'REJECTED', 'CANCELLED')")
            ->orderByDesc('from_date')
            ->get();
    }

    /** The numbers on top of the screen. */
    public function summary(): array
    {
        $sessionId = $this->context->sessionId();
        $today = CarbonImmutable::today();

        return [
            'waiting' => LeaveRequest::query()->where('academic_session_id', $sessionId)->pending()->count(),
            'waiting_days' => (float) LeaveRequest::query()->where('academic_session_id', $sessionId)->pending()->sum('days'),
            'away_today' => count($this->onLeaveOn($today)),
            'this_month' => (float) LeaveRequest::query()
                ->where('academic_session_id', $sessionId)
                ->approved()
                ->whereBetween('from_date', [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()])
                ->sum('days'),
        ];
    }

    /** Days the school is shut, for the date picker to paint. */
    public function pickerHolidays(): array
    {
        return $this->attendance->pickerHolidays();
    }

    /** Everybody who can take leave, in name order. */
    public function staffOnRoll(): Collection
    {
        return Staff::query()
            ->whereIn('status', ['ACTIVE', 'ON_LEAVE'])
            ->orderBy('first_name')->orderBy('last_name')
            ->get();
    }
}
