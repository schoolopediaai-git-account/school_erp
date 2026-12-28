<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\LeaveApplied;
use App\Notifications\LeaveDecided;
use App\Support\Access\Abilities;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use App\Support\Files\Attachment;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff leave: the kinds the school gives, what each person has left, and
 * every application from asking to approving (M17-02, M17-03).
 *
 * The one writer (G-3), and the only place these rules live:
 *
 *   - leave counts the days the school was open. A Sunday or a declared
 *     staff holiday (applies to staff or both) inside a leave is not leave;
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
     * Who decides leave, and so who hears of a new one: super admin and
     * whoever holds this tick (owner, 2026-12-11 - it was four roles by name,
     * so a coordinator given it was never told).
     */
    public const APPROVE = 'leave.approve';

    /** Attaching a photo or a PDF to an application (owner, 2026-11-12). */
    public const ATTACH = 'leave.attach';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AttendanceService $attendance,
        private readonly Attachment $files,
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

    /**
     * A kind added by name alone, from the apply form: here or in the app,
     * by the person asking for the leave (owner, 2026-12-24).
     *
     * It has no yearly limit, because a limited kind would need days given to
     * people first. Without $paid it is unpaid: only the office says that a
     * leave is paid. A name already on the list gives that kind back rather
     * than a second one.
     */
    public function quickType(string $name, bool $paid = false): LeaveType
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Type the name of the leave.'));
        }

        if (mb_strlen($name) > 60) {
            throw DomainRefusal::forField('name', __('The name can be at most 60 letters.'));
        }

        $same = LeaveType::query()->get()
            ->filter(fn (LeaveType $type) => mb_strtolower($type->name) === mb_strtolower($name))
            ->sortByDesc('is_active')
            ->first();

        if ($same && ! $same->is_active) {
            throw DomainRefusal::forField('name', __('The school does not give :name now. Ask the office.', ['name' => $same->name]));
        }

        return $same ?? $this->saveType([
            'code' => $this->freeCode($name),
            'name' => $name,
            'is_paid' => $paid,
        ]);
    }

    /** "Marriage leave" is ML; the next one with the same letters is ML2. */
    private function freeCode(string $name): string
    {
        $letters = collect(preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn (string $word) => mb_strtoupper(mb_substr($word, 0, 1)))
            ->take(6)
            ->implode('') ?: 'L';

        $taken = LeaveType::query()->pluck('code')->map(fn (string $code) => mb_strtoupper($code))->all();
        $code = $letters;

        for ($n = 2; in_array($code, $taken, true); $n++) {
            $code = $letters.$n;
        }

        return $code;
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
            if ($this->attendance->closedReason($day, Holiday::APPLIES_STAFF) === null) {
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
            if ($this->attendance->closedReason($day, Holiday::APPLIES_STAFF) === null) {
                $days[] = $day;
            }
        }

        return $days;
    }

    /**
     * Apply for leave.
     *
     * One photo or PDF may go with it - only from somebody with `leave.attach`
     * (whoever is applying: the person, or the office for them). Without it
     * a file is refused outright, never quietly dropped.
     *
     * @param  array{staff_id: int, leave_type_id: int, from_date: string, to_date: string, half_day?: ?string, reason?: ?string}  $data
     */
    public function apply(array $data, ?int $userId = null, ?UploadedFile $attachment = null): LeaveRequest
    {
        if ($attachment && ! $this->mayAttach($userId ? User::find($userId) : null)) {
            throw new AuthorizationException(__('You are not allowed to attach a document to a leave. Send it without the file, or ask the school.'));
        }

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

        // Stored last, once every rule has passed, so a refused application leaves no file behind.
        $stored = $attachment ? $this->files->storeWithTypeLimits(
            $attachment,
            'leave-files/'.$this->context->schoolId(),
            LeaveRequest::ATTACHMENT_MIMES,
            __('Attach a photo or a PDF.'),
        ) : [];

        try {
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
            ] + $stored);
        } catch (\Throwable $e) {
            $this->files->forget($stored['attachment_disk'] ?? null, $stored['attachment_path'] ?? null);

            throw $e;
        }

        Notification::send($this->approvers($userId), new LeaveApplied($request));

        return $request;
    }

    // -------------------------------------------------------------- the file

    /** Whether this person may send a file with an application. */
    public function mayAttach(?User $user): bool
    {
        return Abilities::allows($user, self::ATTACH);
    }

    /**
     * What a client needs before offering the file box: whether this person
     * may attach, and the limit per kind (Attachment::limits).
     *
     * @return array{can_attach: bool, limits: list<array{kind: string, label: string, types: list<string>, max_kb: int, max_label: string}>}
     */
    public function attachmentRules(?User $user): array
    {
        return [
            'can_attach' => $this->mayAttach($user),
            'limits' => Attachment::limits(LeaveRequest::ATTACHMENT_MIMES),
        ];
    }

    /**
     * Whether this person may open an application's file: their own
     * application, or anybody's with `leave.manage` or `leave.approve`.
     */
    public function mayViewAttachment(?User $user, LeaveRequest $request): bool
    {
        return $user !== null && (
            $this->actsFor($user, $request) || Abilities::allows($user, self::APPROVE)
        );
    }

    /**
     * A short-lived signed address for the file, as a leave note's - handed
     * only to somebody who may open it; null for anybody else, or no file.
     */
    public function attachmentUrl(LeaveRequest $request, ?User $user, int $minutes = 30): ?string
    {
        if (! $request->hasAttachment() || ! $this->mayViewAttachment($user, $request)) {
            return null;
        }

        return URL::temporarySignedRoute('leave.attachment', now()->addMinutes($minutes), ['leaveRequest' => $request->id]);
    }

    public function download(LeaveRequest $request): StreamedResponse
    {
        return $this->files->download(
            $request->attachment_disk,
            $request->attachment_path,
            $request->attachment_name,
            $request->attachment_mime,
            'leave-document',
        );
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
            ->whereHas('role', fn ($q) => $q->whereIn('scope', ['system', 'staff']))
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->with('role')
            ->get()
            ->filter(fn (User $user) => $user->role->isSuperAdmin() || Abilities::allows($user, self::APPROVE))
            ->values();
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

    /** Whether an application can still be taken back: not refused, not already taken back. */
    public function cancellable(LeaveRequest $request): bool
    {
        return ! in_array($request->status, [LeaveRequest::REJECTED, LeaveRequest::CANCELLED], true);
    }

    /**
     * Whether this person acts for the applicant: it is their own, or they
     * have `leave.manage` and act for the whole school.
     */
    public function actsFor(?User $user, LeaveRequest $request): bool
    {
        if (! $user) {
            return false;
        }

        return Abilities::allows($user, 'leave.manage')
            || ($user->staff !== null && (int) $user->staff->id === (int) $request->staff_id);
    }

    /**
     * Whether this person may approve or refuse this application now - what
     * `can_decide` says: it is still waiting and they hold `leave.approve`
     * (over the app, their token must carry it too, as the route asks).
     * Deciding one's own application is not barred, as on the Leave page.
     */
    public function mayDecide(?User $user, LeaveRequest $request): bool
    {
        if (! $user || ! $request->isPending() || ! Abilities::allows($user, self::APPROVE)) {
            return false;
        }

        $token = $user->currentAccessToken();

        return ! $token instanceof PersonalAccessToken || $user->tokenCan(self::APPROVE);
    }

    /** Whether this person may take this application back - what `can_cancel` says. */
    public function mayCancel(?User $user, LeaveRequest $request): bool
    {
        return $this->cancellable($request) && $this->actsFor($user, $request);
    }

    /**
     * The parts of a day one may ask for, with their words: the whole day
     * (no `half_day` sent), or one half of it (LeaveRequest::HALVES).
     *
     * @return list<array{code: ?string, label: string}>
     */
    public function halfDayOptions(): array
    {
        return [
            ['code' => null, 'label' => __('Full day')],
            ...array_map(fn (string $half) => [
                'code' => $half,
                'label' => $half === 'FIRST' ? __('First half') : __('Second half'),
            ], LeaveRequest::HALVES),
        ];
    }

    /**
     * Take an application back. A leave that has already started keeps the
     * days it has run - the register for those days stays as it is.
     */
    public function cancel(LeaveRequest $request, ?int $userId = null): LeaveRequest
    {
        if (! $this->cancellable($request)) {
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
     * Besides a status, $status takes AWAY_TODAY and THIS_MONTH - the slices
     * the screen's figures count, read with the same conditions as summary()
     * and onLeaveOn(), so a figure and the list it opens always agree.
     *
     * @param  string  $status  one of the statuses, "ALL", "AWAY_TODAY" or "THIS_MONTH"
     * @return Collection<int, LeaveRequest>
     */
    public function requests(string $status = LeaveRequest::PENDING, ?int $staffId = null): Collection
    {
        $today = CarbonImmutable::today();

        return LeaveRequest::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->when($status === 'AWAY_TODAY', fn ($q) => $q->approved()->covering($today->toDateString()))
            ->when($status === 'THIS_MONTH', fn ($q) => $this->approvedThisMonth($q, $today))
            ->when(! in_array($status, ['ALL', 'AWAY_TODAY', 'THIS_MONTH'], true), fn ($q) => $q->where('status', $status))
            ->when($staffId, fn ($q) => $q->where('staff_id', $staffId))
            ->with(['staff.photo', 'leaveType', 'decidedBy'])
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
            'this_month' => (float) $this->approvedThisMonth(LeaveRequest::query()->where('academic_session_id', $sessionId), $today)
                ->sum('days'),
        ];
    }

    /**
     * Approved, and starting in this calendar month.
     *
     * @param  Builder<LeaveRequest>  $query
     * @return Builder<LeaveRequest>
     */
    private function approvedThisMonth(Builder $query, CarbonImmutable $today): Builder
    {
        return $query->approved()
            ->whereBetween('from_date', [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()]);
    }

    /** Days the school is shut, for the date picker to paint. */
    public function pickerHolidays(): array
    {
        return $this->attendance->pickerHolidays(Holiday::APPLIES_STAFF);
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
