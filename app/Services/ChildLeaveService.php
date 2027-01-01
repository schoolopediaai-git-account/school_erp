<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\ChildLeaveRequest;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Notifications\ChildLeaveAsked;
use App\Notifications\ChildLeaveDecided;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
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
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Leave for a child: a parent sends a leave note for one of their own
 * children, and the class teacher of the child's section decides it.
 *
 * The one writer and the one reader (G-3). The Leave notes screen and
 * /api/v1/child-leave both call this class, so these rules live only here:
 *
 *   - **asking** is a parent's, for their own children only (ParentScope),
 *     for a child in a class this session. The dates are inside the session,
 *     at most MAX_SPAN_DAYS long, and hold at least one school day (Sundays
 *     and student holidays do not count). Two notes for one child cannot
 *     cover the same day while either is waiting or approved. A note for days
 *     already gone is allowed - the usual note is "he was ill yesterday";
 *   - **deciding** needs the `attendance.child-leave` ability and is for
 *     the class teacher of the child's section; somebody who sees every
 *     class (`students.all`) decides for any section. Refusing needs a reason;
 *   - **taking back** is the parent's, while the note is still waiting;
 *   - **approving writes the register** through AttendanceService: on each
 *     school day of the note up to today, the child is put on Leave - but
 *     only where that day's register for the section was already taken, and
 *     never over a mark other than Absent (a child marked Present came to
 *     school; Late, Half day or an earlier Leave stay as written). Days whose
 *     register is not taken yet, today's and the days to come included, are
 *     not written: the register opens with the child on Leave
 *     (AttendanceService::studentDefault), and the teacher can still change it.
 *
 * Who is told: the class teacher(s) of the section when a note arrives (or,
 * with no class teacher set, whoever may decide it for every class); the
 * parent who sent it when it is decided.
 */
class ChildLeaveService
{
    /** The page, and deciding (Support\Access\Abilities). */
    public const DECIDE = 'attendance.child-leave';

    /** Sending a note for one's own child. */
    public const ASK = 'attendance.child-leave.ask';

    /** Attaching a photo or a PDF to that note (owner, 2026-11-12). */
    public const ATTACH = 'attendance.child-leave.attach';

    /** The longest reason a parent may write, in letters. */
    public const MAX_REASON = 500;

    /** The longest note (approving) or reason (refusing) a teacher may write. */
    public const MAX_DECISION_NOTE = 500;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly TeachingScope $scope,
        private readonly ParentScope $parents,
        private readonly AttendanceService $attendance,
        private readonly Attachment $files,
    ) {}

    // ---------------------------------------------------------------- reads

    public function isParent(?User $user): bool
    {
        return $this->parents->isParent($user);
    }

    /** Whether this person decides for every section, not only their own. */
    public function decidesEverywhere(?User $user): bool
    {
        return ! $this->isParent($user) && $this->scope->seesEverything($user);
    }

    /**
     * The notes this person may see, newest first: a parent's own children's;
     * for staff, the notes they may decide - this session only.
     *
     * Filters: status (a status, or "ALL"), school_class_id, section_id,
     * student_id, search (the child's name or admission number).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<ChildLeaveRequest>
     */
    public function query(User $user, array $filters = []): Builder
    {
        $sessionId = $this->context->sessionId();
        $query = ChildLeaveRequest::query()->where('child_leave_requests.academic_session_id', $sessionId ?? 0);

        if ($this->isParent($user)) {
            $this->parents->onEnrollments($query, $user, 'child_leave_requests');
        } elseif (! Abilities::allows($user, self::DECIDE)) {
            $query->whereRaw('1 = 0');
        } elseif (! $this->decidesEverywhere($user)) {
            $this->scope->onClassTeacherEnrollments($query, $user, $sessionId, 'child_leave_requests');
        }

        $status = (string) ($filters['status'] ?? 'ALL');

        return $query
            ->when(in_array($status, ChildLeaveRequest::STATUSES, true), fn (Builder $q) => $q->where('status', $status))
            ->when($filters['school_class_id'] ?? null, fn (Builder $q, $id) => $q->where('school_class_id', (int) $id))
            ->when($filters['section_id'] ?? null, fn (Builder $q, $id) => $q->where('section_id', (int) $id))
            ->when($filters['student_id'] ?? null, fn (Builder $q, $id) => $q->where('student_id', (int) $id))
            ->when(trim((string) ($filters['search'] ?? '')) !== '', fn (Builder $q) => $q->whereHas(
                'student',
                fn (Builder $s) => $s->search(trim((string) $filters['search'])),
            ))
            ->with(['student', 'schoolClass', 'section', 'askedBy', 'decidedBy'])
            // A waiting note first, the nearest leave first among them.
            ->orderByRaw("field(status, 'PENDING', 'APPROVED', 'REJECTED', 'CANCELLED')")
            ->orderBy('from_date')
            ->orderByDesc('id');
    }

    /**
     * How many notes of each status this person sees, with the same filters
     * as the list (status aside), so a tab's number and its list agree.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function counts(User $user, array $filters = []): array
    {
        $counts = $this->query($user, ['status' => 'ALL'] + $filters)
            ->reorder()
            ->setEagerLoads([])
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return collect(ChildLeaveRequest::STATUSES)->mapWithKeys(fn (string $s) => [$s => (int) ($counts[$s] ?? 0)])->all();
    }

    /**
     * The statuses in the order the tabs show them, each with the school's
     * word for it, and "ALL" last - what a client builds its filter from.
     *
     * @return list<array{code: string, label: string}>
     */
    public function statusOptions(): array
    {
        return [
            ...array_map(fn (string $s) => ['code' => $s, 'label' => ChildLeaveRequest::statusLabel($s)], ChildLeaveRequest::STATUSES),
            ['code' => 'ALL', 'label' => __('All')],
        ];
    }

    /**
     * The dates a note may cover, as ask() checks them: inside this session,
     * at most MAX_SPAN_DAYS calendar days. Null ends when no session is set.
     *
     * @return array{earliest: ?string, latest: ?string, max_days: int}
     */
    public function dateWindow(): array
    {
        $session = $this->context->session();

        return [
            'earliest' => $session?->starts_on?->toDateString(),
            'latest' => $session?->ends_on?->toDateString(),
            'max_days' => ChildLeaveRequest::MAX_SPAN_DAYS,
        ];
    }

    /**
     * What a client needs to write or decide a note within the rules: the
     * file it may attach, how long the words may be, the dates, the statuses.
     * Every number is this class's (or the model's) own, never repeated.
     *
     * `can_attach` is whether this person may send a file at all;
     * `attachment_limits` the limit per kind (Attachment::limits).
     * `max_attachment_kb` (the largest) and `attachment_types` stay for app
     * builds made before the per-kind limits.
     *
     * @return array<string, mixed>
     */
    public function formRules(?User $user = null): array
    {
        return [
            'can_attach' => $this->mayAttach($user),
            'attachment_limits' => Attachment::limits(ChildLeaveRequest::ATTACHMENT_MIMES),
            'max_attachment_kb' => ChildLeaveRequest::MAX_ATTACHMENT_KB,
            'attachment_types' => array_values(array_unique(ChildLeaveRequest::ATTACHMENT_MIMES)),
            'max_reason_length' => self::MAX_REASON,
            'max_decision_note_length' => self::MAX_DECISION_NOTE,
            'dates' => $this->dateWindow(),
            'statuses' => $this->statusOptions(),
        ];
    }

    /** Whether this person may attach a file to a note they send. */
    public function mayAttach(?User $user): bool
    {
        return Abilities::allows($user, self::ATTACH);
    }

    /** One note, if this person may see it. */
    public function find(User $user, int $id): ?ChildLeaveRequest
    {
        return $this->query($user)->whereKey($id)->first();
    }

    /** Whether this person may approve or refuse this note. */
    public function mayDecide(?User $user, ChildLeaveRequest $note): bool
    {
        if (! $user || $this->isParent($user) || ! Abilities::allows($user, self::DECIDE)) {
            return false;
        }

        if ($this->decidesEverywhere($user)) {
            return true;
        }

        return $this->scope->classTeacherSections($user, (int) $note->academic_session_id)->contains(
            fn (array $s) => $s['class'] === (int) $note->school_class_id
                && ($s['section'] === null || $s['section'] === ($note->section_id !== null ? (int) $note->section_id : null)),
        );
    }

    /** Whether this person may take this note back: its parent, while it waits. */
    public function mayCancel(?User $user, ChildLeaveRequest $note): bool
    {
        return $user !== null
            && $note->isPending()
            && in_array((int) $note->student_id, $this->parents->childIds($user) ?? [], true);
    }

    /**
     * Approved notes covering a day, by student id - what the register reads
     * to put a child on leave.
     *
     * @param  list<int>  $studentIds
     * @return array<int, ChildLeaveRequest>
     */
    public function approvedOn(CarbonInterface $date, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return ChildLeaveRequest::query()
            ->approved()
            ->covering(CarbonImmutable::parse($date)->toDateString())
            ->whereIn('student_id', $studentIds)
            ->get()
            ->keyBy('student_id')
            ->all();
    }

    /**
     * The school days between two dates: not Sunday, not a holiday for
     * students, inside the session.
     *
     * @return list<CarbonImmutable>
     */
    public function schoolDays(CarbonInterface $from, CarbonInterface $to): array
    {
        $days = [];

        for ($day = CarbonImmutable::parse($from)->startOfDay(); $day->lte($to); $day = $day->addDay()) {
            if ($this->attendance->closedReason($day, Holiday::APPLIES_STUDENTS) === null) {
                $days[] = $day;
            }
        }

        return $days;
    }

    // ---------------------------------------------------------------- asking

    /**
     * A parent sends a leave note for their child.
     *
     * @param  array{student_id?: mixed, from_date?: mixed, to_date?: mixed, reason?: mixed}  $data
     */
    public function ask(User $user, array $data, ?UploadedFile $attachment = null): ChildLeaveRequest
    {
        $studentId = (int) ($data['student_id'] ?? 0);

        if (! $this->isParent($user) || ! in_array($studentId, $this->parents->childIds($user) ?? [], true)) {
            throw new AuthorizationException(__('This is not one of your children.'));
        }

        if ($attachment && ! $this->mayAttach($user)) {
            throw new AuthorizationException(__('You are not allowed to attach a document to a leave request. Send the request without it, or ask the school.'));
        }

        /** @var Student $student */
        $student = Student::query()->findOrFail($studentId);
        $enrollment = $this->enrollment($student);

        if (! $enrollment) {
            throw new DomainRefusal(__(':name is not in a class this year, so there is no attendance to take leave from.', ['name' => $student->fullName()]));
        }

        $from = $this->date($data['from_date'] ?? null, 'from_date', __('Choose the first day of leave.'));
        $to = ($data['to_date'] ?? null) ? $this->date($data['to_date'], 'to_date', __('Choose the last day of leave.')) : $from;

        if ($to->lt($from)) {
            throw DomainRefusal::forField('to_date', __('The last day cannot be before the first day.'));
        }

        if ($from->diffInDays($to) + 1 > ChildLeaveRequest::MAX_SPAN_DAYS) {
            throw DomainRefusal::forField('to_date', __('One note can cover at most :days days. Send another note for the rest.', ['days' => ChildLeaveRequest::MAX_SPAN_DAYS]));
        }

        $window = $this->dateWindow();

        if (($window['earliest'] && $from->lt($window['earliest'])) || ($window['latest'] && $to->gt($window['latest']))) {
            throw DomainRefusal::forField('from_date', __('Those dates are outside this school year.'));
        }

        $days = count($this->schoolDays($from, $to));

        if ($days === 0) {
            throw DomainRefusal::forField('from_date', __('The school is closed on those days, so no leave is needed.'));
        }

        $reason = trim((string) ($data['reason'] ?? ''));

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Write why the child will be away.'));
        }

        if (mb_strlen($reason) > self::MAX_REASON) {
            throw DomainRefusal::forField('reason', __('Keep the reason under :max letters.', ['max' => self::MAX_REASON]));
        }

        $this->assertFree($student, $from, $to);

        $stored = $attachment ? $this->files->storeWithTypeLimits(
            $attachment,
            'child-leave/'.$this->context->schoolId(),
            ChildLeaveRequest::ATTACHMENT_MIMES,
            __('Attach a photo or a PDF.'),
        ) : [];

        $note = DB::transaction(fn () => ChildLeaveRequest::create([
            'school_id' => $enrollment->school_id,
            'academic_session_id' => $enrollment->academic_session_id,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'school_class_id' => $enrollment->school_class_id,
            'section_id' => $enrollment->section_id,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'days' => $days,
            'reason' => $reason,
            'status' => ChildLeaveRequest::PENDING,
            'asked_by' => $user->id,
        ] + $stored));

        $note->load(['student', 'schoolClass', 'section', 'askedBy']);

        Notification::send($this->deciders($note, $user->id), new ChildLeaveAsked($note));

        return $note;
    }

    /** The parent takes back a note that is still waiting. */
    public function cancel(User $user, ChildLeaveRequest $note): ChildLeaveRequest
    {
        if (! in_array((int) $note->student_id, $this->parents->childIds($user) ?? [], true)) {
            throw new AuthorizationException(__('This is not one of your children.'));
        }

        return DB::transaction(function () use ($user, $note) {
            $locked = $this->lock($note);

            if (! $locked->isPending()) {
                throw new DomainRefusal(__('Only a request that is still waiting can be taken back.'));
            }

            $locked->update([
                'status' => ChildLeaveRequest::CANCELLED,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ]);

            return $locked->fresh(['student', 'schoolClass', 'section', 'askedBy', 'decidedBy']);
        });
    }

    // -------------------------------------------------------------- deciding

    /**
     * Approve a note, and put the child on leave in the registers already
     * taken for its days.
     *
     * @return array{note: ChildLeaveRequest, marked: int} marked: register days changed to Leave
     */
    public function approve(User $user, ChildLeaveRequest $note, ?string $comment = null): array
    {
        $this->authorizeDecision($user, $note);

        $result = DB::transaction(function () use ($user, $note, $comment) {
            $locked = $this->lock($note);

            if (! $locked->isPending()) {
                throw new DomainRefusal(__('This note was already :status.', ['status' => mb_strtolower(ChildLeaveRequest::statusLabel($locked->status))]));
            }

            $locked->update([
                'status' => ChildLeaveRequest::APPROVED,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'decision_note' => mb_substr(trim((string) $comment), 0, self::MAX_DECISION_NOTE) ?: null,
            ]);

            return ['note' => $locked, 'marked' => $this->writeRegister($locked, $user->id)];
        });

        $note = $result['note']->fresh(['student', 'schoolClass', 'section', 'askedBy', 'decidedBy']);
        $this->tellParent($note);

        return ['note' => $note, 'marked' => $result['marked']];
    }

    /** Refuse a note. The reason goes to the parent. */
    public function reject(User $user, ChildLeaveRequest $note, ?string $reason): ChildLeaveRequest
    {
        $this->authorizeDecision($user, $note);

        $reason = trim((string) $reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Write why the leave is not approved. The parent will read it.'));
        }

        $saved = DB::transaction(function () use ($user, $note, $reason) {
            $locked = $this->lock($note);

            if (! $locked->isPending()) {
                throw new DomainRefusal(__('This note was already :status.', ['status' => mb_strtolower(ChildLeaveRequest::statusLabel($locked->status))]));
            }

            $locked->update([
                'status' => ChildLeaveRequest::REJECTED,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'decision_note' => mb_substr($reason, 0, self::MAX_DECISION_NOTE),
            ]);

            return $locked;
        });

        $saved = $saved->fresh(['student', 'schoolClass', 'section', 'askedBy', 'decidedBy']);
        $this->tellParent($saved);

        return $saved;
    }

    // -------------------------------------------------------------- the file

    /** A short-lived signed address for the attachment, as homework does it. */
    public function attachmentUrl(ChildLeaveRequest $note, int $minutes = 30): ?string
    {
        if (! $note->hasAttachment()) {
            return null;
        }

        return URL::temporarySignedRoute('child-leave.attachment', now()->addMinutes($minutes), ['note' => $note->id]);
    }

    public function download(ChildLeaveRequest $note): StreamedResponse
    {
        return $this->files->download(
            $note->attachment_disk,
            $note->attachment_path,
            $note->attachment_name,
            $note->attachment_mime,
            'leave-note',
        );
    }

    // --------------------------------------------------------------- helpers

    private function authorizeDecision(User $user, ChildLeaveRequest $note): void
    {
        if (! $this->mayDecide($user, $note)) {
            throw new AuthorizationException($this->isParent($user)
                ? __('Only the school can approve a leave request.')
                : __('This note is for a section you are not class teacher of.'));
        }
    }

    /** Re-read the row under a lock, so two people deciding at once cannot both win. */
    private function lock(ChildLeaveRequest $note): ChildLeaveRequest
    {
        /** @var ChildLeaveRequest */
        return ChildLeaveRequest::query()->whereKey($note->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Put the child on leave on the note's days whose register was already
     * taken, over an Absent or a missing mark only. The rule is in the class
     * docblock.
     */
    private function writeRegister(ChildLeaveRequest $note, int $userId): int
    {
        $enrollment = Enrollment::query()
            ->where('student_id', $note->student_id)
            ->where('academic_session_id', $note->academic_session_id)
            ->first();

        if (! $enrollment) {
            return 0;
        }

        $today = CarbonImmutable::today();
        $marked = 0;

        foreach ($this->schoolDays($note->from_date, $note->to_date) as $day) {
            if ($day->gt($today)) {
                break;
            }

            $existing = StudentAttendance::query()
                ->where('student_id', $note->student_id)
                ->whereDate('date', $day->toDateString())
                ->value('status');

            $writes = $existing !== null
                ? $existing === AttendanceStatus::ABSENT
                : $this->attendance->sectionMarkedOn((int) $enrollment->school_class_id, $enrollment->section_id !== null ? (int) $enrollment->section_id : null, $day);

            if (! $writes) {
                continue;
            }

            $this->attendance->markStudentDay($enrollment, $day, AttendanceStatus::LEAVE, __('Leave request from parent'), $userId);
            $marked++;
        }

        return $marked;
    }

    private function assertFree(Student $student, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $clash = ChildLeaveRequest::query()
            ->where('student_id', $student->id)
            ->whereIn('status', [ChildLeaveRequest::PENDING, ChildLeaveRequest::APPROVED])
            ->whereDate('from_date', '<=', $to->toDateString())
            ->whereDate('to_date', '>=', $from->toDateString())
            ->first();

        if ($clash) {
            throw DomainRefusal::forField('from_date', __(':name already has a leave request for :dates (:status).', [
                'name' => $student->fullName(),
                'dates' => $clash->dateLabel(),
                'status' => mb_strtolower(ChildLeaveRequest::statusLabel($clash->status)),
            ]));
        }
    }

    private function enrollment(Student $student): ?Enrollment
    {
        return Enrollment::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $this->context->sessionId() ?? 0)
            ->where('status', 'ACTIVE')
            ->first();
    }

    private function date(mixed $value, string $field, string $missing): CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            throw DomainRefusal::forField($field, $missing);
        }

        $value = trim($value);

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            $date = null;
        }

        // "2026-02-30" parses as 2 March; a date that does not read back the same is not a date.
        if (! $date || $date->format('Y-m-d') !== $value) {
            throw DomainRefusal::forField($field, __('Give the date as YYYY-MM-DD.'));
        }

        return $date;
    }

    /**
     * Who hears about a new note: the class teacher(s) of the child's
     * section; with none set, whoever may decide it for every class. Never
     * the person who sent it.
     *
     * @return Collection<int, User>
     */
    public function deciders(ChildLeaveRequest $note, ?int $except = null): Collection
    {
        $users = ClassTeacher::query()
            ->where('academic_session_id', $note->academic_session_id)
            ->where('school_class_id', $note->school_class_id)
            ->where(fn (Builder $q) => $q->whereNull('section_id')->orWhere('section_id', $note->section_id))
            ->with('staff.user')
            ->get()
            ->map(fn (ClassTeacher $ct) => $ct->staff?->user)
            ->filter()
            ->unique('id');

        if ($users->isEmpty()) {
            $users = User::query()
                ->whereHas('staff')
                ->with('role')
                ->get()
                ->filter(fn (User $u) => Abilities::allows($u, self::DECIDE) && $this->scope->seesEverything($u));
        }

        return $users
            ->filter(fn (User $u) => $u->id !== $except && Abilities::allows($u, self::DECIDE))
            ->values();
    }

    private function tellParent(ChildLeaveRequest $note): void
    {
        $note->askedBy?->notify(new ChildLeaveDecided($note));
    }
}
