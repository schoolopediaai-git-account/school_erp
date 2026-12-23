<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\AppointmentSetting;
use App\Models\AppointmentUpdate;
use App\Models\Guardian;
use App\Models\Holiday;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Notifications\AppointmentCancelled;
use App\Notifications\AppointmentDecided;
use App\Notifications\AppointmentMeetingAssigned;
use App\Notifications\AppointmentReminder;
use App\Notifications\AppointmentRequested;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\PhoneTokens;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Parent appointments (docs/design/appointments-plan.md): the one writer and
 * the one reader. The Appointments page, the dashboard card, /api/v1 (parent
 * and staff app), the chatbot and appointments:remind all call this class, so
 * every rule lives only here.
 *
 * **Asking** is a parent's, for their own children only (ParentScope): whom
 * to meet (the appointment_with list), a day from today up to
 * AppointmentSetting::book_days_ahead days ahead that is neither a Sunday nor
 * on the Holiday list (any holiday - students', staff's or both), a time slot
 * (appointment_slot) and a reason. A family holds at most one open (waiting
 * or confirmed) appointment per person to meet per day.
 *
 * **The desk** is whoever holds `frontdesk.appointments` - by ability, never
 * by role name, so a school that ticks it for the accountant on Settings ->
 * Permissions brings the accountant in, notifications included. Confirming
 * (and moving an already confirmed one), declining and marking met / did not
 * come need its Edit; writing one in for a parent who phoned needs its Add.
 *
 * **Two people at once** (the phone and the desktop): every change re-reads
 * the row under a lock. An appointment that has moved on meanwhile is
 * refused with "Already confirmed by Rina Pal." (ValidationException on
 * `status`). A caller that sends the status it showed (`seen_status`) is
 * refused the same way when it no longer holds - which is what stops a
 * second Confirm pressed on a stale screen from silently moving a time the
 * other person just gave.
 *
 * Every change writes one AppointmentUpdate row. Who is told: the desk when
 * a parent asks or cancels; the parent when the desk confirms, moves or
 * declines, and on the morning of the day (remindToday).
 *
 * Refusals are ValidationException keyed by the field (student_id,
 * meet_with_id, slot_id, asked_on, reason, confirmed_on, confirmed_time,
 * meet_staff_id, note_to_parent, decline_reason_id, decline_note,
 * add_to_visitor_book) or `status` for "this appointment cannot do that
 * now"; somebody else's child or a missing ability is AuthorizationException.
 */
class AppointmentService
{
    /** The Appointments page: seeing, and being told. */
    public const PAGE = 'frontdesk.appointments';

    /** Writing one in at the desk. */
    public const ADD = 'frontdesk.appointments:add';

    /** Confirming, moving, declining, marking met or did not come. */
    public const EDIT = 'frontdesk.appointments:edit';

    /**
     * Removing one (a soft delete - the row and its history are kept). Only
     * admin and principal start with it; the school ticks it for any other
     * role on Settings -> Permissions (owner, 2026-11-10).
     */
    public const DELETE = 'frontdesk.appointments:delete';

    /** A parent asking, from the app. */
    public const ASK = 'appointments.child';

    /** What the member of staff named to check appointments is given. */
    public const HANDLER_ABILITIES = [self::PAGE, self::ADD, self::EDIT, 'dashboard.appointments'];

    /** Relations every reader wants. */
    private const WITH = ['student.currentEnrollment.schoolClass', 'student.currentEnrollment.section', 'guardian', 'requester', 'meetWith', 'slot', 'declineReason', 'meetStaff.photo', 'decider', 'updates.user'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly ParentScope $parents,
        private readonly LookupCatalogue $lookups,
    ) {}

    // ------------------------------------------------------------ settings

    /** How many days ahead of today a parent may ask for. */
    public function daysAhead(): int
    {
        return max(0, (int) AppointmentSetting::current()->book_days_ahead);
    }

    /** Change "book up to N days ahead". Needs the page's Edit. */
    public function saveDaysAhead(User $user, int $days): AppointmentSetting
    {
        $this->authorizeDesk($user, self::EDIT);

        if ($days < 1 || $days > AppointmentSetting::MAX_DAYS_AHEAD) {
            throw ValidationException::withMessages(['book_days_ahead' => __('Choose between 1 and :max days.', ['max' => AppointmentSetting::MAX_DAYS_AHEAD])]);
        }

        $setting = AppointmentSetting::current();
        $setting->update(['book_days_ahead' => $days, 'updated_by' => $user->id]);

        return $setting;
    }

    /**
     * The member of staff named to check appointments. Null when nobody is
     * named, or the one named can no longer sign in: then everybody holding
     * the page is told again, so a request never goes unseen.
     */
    public function handler(): ?User
    {
        try {
            $id = AppointmentSetting::query()->value('handler_user_id');
        } catch (Throwable) {
            return null; // Files uploaded before the update SQL.
        }

        return $id === null ? null : User::query()->whereKey($id)->whereNull('blocked_at')->first();
    }

    /** Whether this login gets the Appointments card on its dashboard. */
    public function showsOnDashboard(User $user): bool
    {
        $handler = $this->handler();

        return $handler === null || $handler->id === $user->id;
    }

    /**
     * Who can be named: active staff with a login.
     *
     * @return array<int, string> user id => name
     */
    public function handlerOptions(): array
    {
        return User::query()
            ->whereNull('blocked_at')
            ->whereHas('staff', fn ($q) => $q->where('status', 'ACTIVE'))
            ->with(['staff', 'role'])
            ->get()
            ->reject(fn (User $u) => $this->parents->isParent($u))
            ->mapWithKeys(fn (User $u) => [$u->id => trim($u->staff->fullName().($u->role ? ' ('.$u->role->name.')' : ''))])
            ->sort()
            ->all();
    }

    /**
     * Name who checks appointments, or nobody (null). Deciding who does what
     * is the admin's and principal's: Settings -> Permissions.
     */
    public function setHandler(User $actor, ?int $userId): void
    {
        if (! Abilities::allows($actor, 'settings.permissions')) {
            throw new AuthorizationException(__('You cannot change who checks appointments. Ask the admin.'));
        }

        if ($userId !== null && ! array_key_exists($userId, $this->handlerOptions())) {
            throw ValidationException::withMessages(['handler' => __('Pick the person from the list.')]);
        }

        $setting = AppointmentSetting::current();
        $before = $setting->handler_user_id;
        $setting->update(['handler_user_id' => $userId, 'updated_by' => $actor->id]);

        // What they may open changes now, on the web and on a signed-in phone.
        app(PhoneTokens::class)->refresh(array_values(array_filter([$before, $userId])));
    }

    // ------------------------------------------------------------ a parent

    /**
     * What the parent app's "Book appointment" form is built from: their
     * children, whom they may meet, the slots, and the days - the first and
     * last they may pick, and the closed days between (Sundays and holidays).
     *
     * @return array{children: list<array<string, mixed>>, meet_with: list<array{id: int, code: string, name: string}>, slots: list<array{id: int, code: string, name: string}>, closed_dates: list<string>, min_date: string, max_date: string, max_reason_length: int}
     */
    public function options(User $parent): array
    {
        $this->assertParent($parent);

        $today = CarbonImmutable::today();
        $last = $today->addDays($this->daysAhead());

        return [
            'children' => $this->children($parent)->map(fn (Student $s) => [
                'id' => (int) $s->id,
                'name' => $s->fullName(),
                'first_name' => (string) $s->first_name,
                'admission_no' => $s->admission_no,
                'class_label' => $s->currentEnrollment?->classLabel(),
            ])->values()->all(),
            'meet_with' => $this->listOptions('appointment_with'),
            'slots' => $this->listOptions('appointment_slot'),
            'closed_dates' => $this->closedDates($today, $last),
            'min_date' => $today->toDateString(),
            'max_date' => $last->toDateString(),
            'max_reason_length' => Appointment::MAX_TEXT,
        ];
    }

    /**
     * A parent asks for an appointment for one of their children.
     *
     * @param  array<string, mixed>  $data  student_id, meet_with_id, slot_id, asked_on (Y-m-d), reason
     */
    public function request(User $parent, array $data): Appointment
    {
        $this->assertParent($parent);
        $childIds = $this->parents->childIds($parent) ?? [];
        $studentId = (int) ($data['student_id'] ?? 0);

        if (! in_array($studentId, $childIds, true)) {
            throw new AuthorizationException(__('This is not one of your children.'));
        }

        $meetWithId = $this->listId('appointment_with', $data['meet_with_id'] ?? null, 'meet_with_id', __('Choose whom you want to meet.'));
        $slotId = $this->listId('appointment_slot', $data['slot_id'] ?? null, 'slot_id', __('Choose a time.'));
        $day = $this->date($data['asked_on'] ?? null, 'asked_on', __('Choose the day.'));
        $this->assertBookable($day);
        $reason = $this->text($data['reason'] ?? null, 'reason', __('Write why you want to meet.'));

        $appointment = DB::transaction(function () use ($parent, $childIds, $studentId, $meetWithId, $slotId, $day, $reason) {
            // The family's children, locked: two taps of Send (or both
            // parents at once) cannot both pass the check below.
            Student::query()->whereKey($childIds)->lockForUpdate()->get(['id']);

            $clash = Appointment::query()
                ->whereIn('student_id', $childIds)
                ->whereIn('status', Appointment::OPEN)
                ->where('meet_with_id', $meetWithId)
                ->whereRaw('COALESCE(confirmed_on, asked_on) = ?', [$day->toDateString()])
                ->exists();

            if ($clash) {
                throw ValidationException::withMessages(['asked_on' => __('You already have an appointment to meet :with on :date.', [
                    'with' => $this->lookups->label($meetWithId),
                    'date' => $day->format('d/m/Y'),
                ])]);
            }

            $appointment = Appointment::create([
                'academic_session_id' => $this->context->sessionId(),
                'student_id' => $studentId,
                'guardian_id' => $parent->guardian?->id,
                'requested_by' => $parent->id,
                'meet_with_id' => $meetWithId,
                'slot_id' => $slotId,
                'asked_on' => $day->toDateString(),
                'reason' => $reason,
                'status' => Appointment::WAITING,
                'source' => Appointment::SOURCE_APP,
                'created_by' => $parent->id,
            ]);

            $this->writeUpdate($appointment, null, Appointment::WAITING, null, $parent);

            return $appointment;
        });

        $appointment = $this->reload($appointment);
        Notification::send($this->deskUsers($parent->id), new AppointmentRequested($appointment));

        return $appointment;
    }

    /** The parent cancels one still to happen - waiting, or confirmed for today or later. */
    public function cancelByParent(User $parent, Appointment $appointment, ?string $note = null): Appointment
    {
        $this->assertParent($parent);

        if (! in_array((int) $appointment->student_id, $this->parents->childIds($parent) ?? [], true)) {
            throw new AuthorizationException(__('This is not one of your children.'));
        }

        $note = $this->text($note, 'note', null);

        $saved = DB::transaction(function () use ($parent, $appointment, $note) {
            $locked = $this->lock($appointment);

            if (! $locked->isOpen()) {
                throw $this->already($locked);
            }

            if ($locked->day()->lt(CarbonImmutable::today())) {
                throw ValidationException::withMessages(['status' => __('The day of this appointment has passed.')]);
            }

            $from = $locked->status;
            $locked->update(['status' => Appointment::CANCELLED]);
            $this->writeUpdate($locked, $from, Appointment::CANCELLED, $note, $parent);

            return $locked;
        });

        $saved = $this->reload($saved);
        Notification::send($this->deskUsers($parent->id), new AppointmentCancelled($saved));

        return $saved;
    }

    /**
     * A parent's own children's appointments, the latest day first.
     *
     * @return Builder<Appointment>
     */
    public function forParent(User $parent): Builder
    {
        $ids = $this->parents->childIds($parent);

        return Appointment::query()
            ->whereIn('student_id', $ids ?: [0])
            ->with(self::WITH)
            ->orderByRaw('COALESCE(confirmed_on, asked_on) DESC')
            ->orderByDesc('id');
    }

    /** The parent's next confirmed appointment, today or later - the app home's card. */
    public function nextForParent(User $parent): ?Appointment
    {
        /** @var Appointment|null */
        return $this->forParent($parent)
            ->reorder()
            ->where('status', Appointment::CONFIRMED)
            ->whereDate('confirmed_on', '>=', CarbonImmutable::today()->toDateString())
            ->orderBy('confirmed_on')
            ->orderBy('confirmed_time')
            ->first();
    }

    /** Whether this parent may still cancel it. */
    public function mayCancel(?User $user, Appointment $appointment): bool
    {
        return $user !== null
            && $appointment->isOpen()
            && ! $appointment->day()->lt(CarbonImmutable::today())
            && in_array((int) $appointment->student_id, $this->parents->childIds($user) ?? [], true);
    }

    // ------------------------------------------------------------ the desk

    /** Whether this login is the desk: holds the page, and is not a parent. */
    public function isDesk(?User $user): bool
    {
        return $user !== null && ! $this->parents->isParent($user) && Abilities::allows($user, self::PAGE);
    }

    /**
     * The appointments the desk sees - all of them, for whoever holds the
     * page; nothing for anybody else.
     *
     * Filters: status (a status; empty or null for every one), from / to
     * (Y-m-d, on the day it is for - the confirmed day, else the day asked),
     * meet_with_id, search (the student's name or admission number, the
     * parent's name or mobile).
     *
     * Order: waiting and confirmed ones the nearest day first; the others the
     * latest first.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Appointment>
     */
    public function staffQuery(User $staff, array $filters = []): Builder
    {
        // Only the session picked in the top bar (owner, 2026-12-06):
        // Appointment has no session scope, the id is only stamped on create.
        $query = Appointment::query()->with(self::WITH)
            ->where('appointments.academic_session_id', $this->context->sessionId());

        if (! $this->isDesk($staff)) {
            return $query->whereRaw('1 = 0');
        }

        $status = (string) ($filters['status'] ?? '');

        if (in_array($status, Appointment::STATUSES, true)) {
            $query->where('status', $status);
        }

        if ($this->isDate($filters['from'] ?? null)) {
            $query->whereRaw('COALESCE(confirmed_on, asked_on) >= ?', [$filters['from']]);
        }

        if ($this->isDate($filters['to'] ?? null)) {
            $query->whereRaw('COALESCE(confirmed_on, asked_on) <= ?', [$filters['to']]);
        }

        if (($filters['meet_with_id'] ?? null) !== null && (int) $filters['meet_with_id'] > 0) {
            $query->where('meet_with_id', (int) $filters['meet_with_id']);
        }

        $term = trim((string) ($filters['search'] ?? ''));

        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(fn (Builder $q) => $q
                ->whereHas('student', fn (Builder $s) => $s->search($term))
                ->orWhereHas('guardian', fn (Builder $g) => $g->where('name', 'like', $like)->orWhere('mobile', 'like', $like)));
        }

        return in_array($status, Appointment::OPEN, true)
            ? $query->orderByRaw('COALESCE(confirmed_on, asked_on)')->orderBy('confirmed_time')->orderBy('id')
            : $query->orderByRaw('COALESCE(confirmed_on, asked_on) DESC')->orderByDesc('confirmed_time')->orderByDesc('id');
    }

    /** One appointment, if the desk may see it. */
    public function findForStaff(User $staff, int $id): ?Appointment
    {
        /** @var Appointment|null */
        return $this->staffQuery($staff)->whereKey($id)->first();
    }

    /**
     * The strip above the list and the dashboard card: waiting for an
     * answer, and confirmed for today.
     *
     * @return array{waiting: int, today: int}
     */
    public function counts(User $staff): array
    {
        if (! $this->isDesk($staff)) {
            return ['waiting' => 0, 'today' => 0];
        }

        $sessionId = $this->context->sessionId();

        return [
            'waiting' => Appointment::query()->where('academic_session_id', $sessionId)->where('status', Appointment::WAITING)->count(),
            'today' => Appointment::query()->where('academic_session_id', $sessionId)->where('status', Appointment::CONFIRMED)->whereDate('confirmed_on', CarbonImmutable::today()->toDateString())->count(),
        ];
    }

    /**
     * Today's confirmed appointments, by time.
     *
     * @return Collection<int, Appointment>
     */
    public function today(User $staff): Collection
    {
        if (! $this->isDesk($staff)) {
            return collect();
        }

        return Appointment::query()
            ->with(self::WITH)
            ->where('status', Appointment::CONFIRMED)
            ->whereDate('confirmed_on', CarbonImmutable::today()->toDateString())
            ->orderBy('confirmed_time')
            ->orderBy('id')
            ->get();
    }

    /**
     * A parent phoned or walked in: the desk writes the appointment in,
     * confirmed straight away (source desk). The family's parent logins are
     * told on the app.
     *
     * @param  array<string, mixed>  $data  student_id, meet_with_id, slot_id?, confirmed_on (Y-m-d), confirmed_time (H:i), reason, meet_staff_id?
     */
    public function createAtDesk(User $staff, array $data): Appointment
    {
        $this->authorizeDesk($staff, self::ADD);

        $student = ($data['student_id'] ?? null) ? Student::query()->find((int) $data['student_id']) : null;

        if (! $student) {
            throw ValidationException::withMessages(['student_id' => __('Choose the student.')]);
        }

        $meetWithId = $this->listId('appointment_with', $data['meet_with_id'] ?? null, 'meet_with_id', __('Choose whom the parent will meet.'));
        $slotId = ($data['slot_id'] ?? null) ? $this->listId('appointment_slot', $data['slot_id'], 'slot_id', __('Choose a time.')) : null;
        $day = $this->date($data['confirmed_on'] ?? null, 'confirmed_on', __('Choose the day.'));

        if ($day->lt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['confirmed_on' => __('The day cannot be before today.')]);
        }

        $time = $this->time($data['confirmed_time'] ?? null);
        $reason = $this->text($data['reason'] ?? null, 'reason', __('Write why the parent wants to meet.'));
        $staffId = $this->staffId($data['meet_staff_id'] ?? null);

        $guardian = Guardian::query()
            ->where('family_id', $student->family_id ?? 0)
            ->orderByDesc('is_primary_contact')
            ->orderBy('id')
            ->first();

        $appointment = DB::transaction(function () use ($staff, $student, $guardian, $meetWithId, $slotId, $day, $time, $reason, $staffId) {
            $appointment = Appointment::create([
                'academic_session_id' => $this->context->sessionId(),
                'student_id' => $student->id,
                'guardian_id' => $guardian?->id,
                'requested_by' => null,
                'meet_with_id' => $meetWithId,
                'slot_id' => $slotId,
                'asked_on' => $day->toDateString(),
                'reason' => $reason,
                'status' => Appointment::CONFIRMED,
                'confirmed_on' => $day->toDateString(),
                'confirmed_time' => $time,
                'meet_staff_id' => $staffId,
                'source' => Appointment::SOURCE_DESK,
                'decided_by' => $staff->id,
                'decided_at' => now(),
                // Its own confirmation push is reminder enough today.
                'reminded_at' => $day->isToday() ? now() : null,
                'created_by' => $staff->id,
            ]);

            $this->writeUpdate($appointment, null, Appointment::CONFIRMED, __('Written in at the desk for :when.', ['when' => $this->when($appointment)]), $staff);

            return $appointment;
        });

        $appointment = $this->reload($appointment);
        Notification::send($this->parentUsers($appointment), new AppointmentDecided($appointment, AppointmentDecided::CONFIRMED));
        $this->tellMeetingStaff($appointment, $staff);

        return $appointment;
    }

    /**
     * Confirm a time - the parent's day and slot, or another - or move one
     * already confirmed. The parent is told when it is first confirmed and
     * whenever the day or time moves.
     *
     * @param  array<string, mixed>  $data  confirmed_on (Y-m-d), confirmed_time (H:i), meet_staff_id?, note_to_parent?, seen_status?
     */
    public function confirm(User $staff, Appointment $appointment, array $data): Appointment
    {
        $this->authorizeDesk($staff, self::EDIT);

        $day = $this->date($data['confirmed_on'] ?? null, 'confirmed_on', __('Choose the day.'));

        if ($day->lt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['confirmed_on' => __('The day cannot be before today.')]);
        }

        $time = $this->time($data['confirmed_time'] ?? null);
        $staffId = $this->staffId($data['meet_staff_id'] ?? null);
        $note = $this->text($data['note_to_parent'] ?? null, 'note_to_parent', null);
        $seen = isset($data['seen_status']) ? (string) $data['seen_status'] : null;

        [$saved, $outcome, $before] = DB::transaction(function () use ($staff, $appointment, $day, $time, $staffId, $note, $seen) {
            $locked = $this->lock($appointment);
            $this->assertSeen($locked, $seen);

            if (! $locked->isOpen()) {
                throw $this->already($locked);
            }

            $from = $locked->status;
            $before = ['staff' => $locked->meet_staff_id, 'on' => $locked->confirmed_on?->toDateString(), 'time' => $locked->confirmed_time];
            $moved = $from === Appointment::CONFIRMED
                && ($locked->confirmed_on?->toDateString() !== $day->toDateString() || $locked->confirmed_time !== $time);
            $outcome = match (true) {
                $from === Appointment::WAITING => AppointmentDecided::CONFIRMED,
                $moved => AppointmentDecided::RESCHEDULED,
                default => null,
            };

            $locked->update([
                'status' => Appointment::CONFIRMED,
                'confirmed_on' => $day->toDateString(),
                'confirmed_time' => $time,
                'meet_staff_id' => $staffId,
                'note_to_parent' => $note,
                'decided_by' => $staff->id,
                'decided_at' => now(),
                // Confirmed (or moved) to today: this push is the reminder.
                // Moved to another day: that morning's reminder is still due.
                'reminded_at' => $day->isToday() ? now() : ($outcome !== null ? null : $locked->reminded_at),
            ]);

            $this->writeUpdate($locked, $from, Appointment::CONFIRMED, match ($outcome) {
                AppointmentDecided::RESCHEDULED => __('Moved to :when.', ['when' => $this->when($locked)]),
                AppointmentDecided::CONFIRMED => __('Confirmed for :when.', ['when' => $this->when($locked)]),
                default => __('Details changed.'),
            }, $staff);

            return [$locked, $outcome, $before];
        });

        $saved = $this->reload($saved);

        if ($outcome !== null) {
            Notification::send($this->parentUsers($saved), new AppointmentDecided($saved, $outcome));
        }

        // The person who meets the parent: told when they are first named,
        // and when the day or time of their meeting moves.
        if ($saved->meet_staff_id !== null) {
            $named = (int) $before['staff'] !== (int) $saved->meet_staff_id;
            $shifted = ! $named && ($before['on'] !== $saved->confirmed_on?->toDateString() || $before['time'] !== $saved->confirmed_time);

            if ($named || $shifted) {
                $this->tellMeetingStaff($saved, $staff, moved: $shifted);
            }
        }

        return $saved;
    }

    /** Decline - with a reason from the list, and a note when the reason works as Other. */
    public function decline(User $staff, Appointment $appointment, int $reasonId, ?string $note = null, ?string $seenStatus = null): Appointment
    {
        $this->authorizeDesk($staff, self::EDIT);

        $code = $this->lookups->code($reasonId);

        if ($code === null || ! in_array($reasonId, $this->lookups->idsOf('appointment_decline_reason'), true)
            || ! in_array($code, $this->lookups->codes('appointment_decline_reason', activeOnly: true), true)) {
            throw ValidationException::withMessages(['decline_reason_id' => __('Choose why it is declined.')]);
        }

        $needsNote = $this->lookups->mapsTo('appointment_decline_reason', $code) === 'OTHER';
        $note = $this->text($note, 'decline_note', $needsNote ? __('Write why it is declined. The parent will read it.') : null);

        $saved = DB::transaction(function () use ($staff, $appointment, $reasonId, $note, $seenStatus) {
            $locked = $this->lock($appointment);
            $this->assertSeen($locked, $seenStatus);

            if (! $locked->isOpen()) {
                throw $this->already($locked);
            }

            $from = $locked->status;
            $locked->update([
                'status' => Appointment::DECLINED,
                'decline_reason_id' => $reasonId,
                'decline_note' => $note,
                'decided_by' => $staff->id,
                'decided_at' => now(),
            ]);

            $this->writeUpdate($locked, $from, Appointment::DECLINED, trim($this->lookups->label($reasonId).($note ? ' — '.$note : '')), $staff);

            return $locked;
        });

        $saved = $this->reload($saved);
        Notification::send($this->parentUsers($saved), new AppointmentDecided($saved, AppointmentDecided::DECLINED));

        return $saved;
    }

    /**
     * The meeting happened (done) or the parent did not come (no_show) - for
     * a confirmed appointment, on its day or after. "Add to visitor book"
     * writes the visit through VisitorService (needs the visitor book's Add).
     */
    public function markDone(User $staff, Appointment $appointment, bool $noShow = false, bool $addToVisitorBook = false, ?string $seenStatus = null): Appointment
    {
        $this->authorizeDesk($staff, self::EDIT);

        $toBook = $addToVisitorBook && ! $noShow;

        if ($toBook && ! Abilities::allows($staff, 'frontdesk.visitors:add')) {
            throw ValidationException::withMessages(['add_to_visitor_book' => __('You cannot write in the visitor book. Untick it, or ask the admin.')]);
        }

        return $this->finish($staff, $appointment, $noShow, $toBook, $seenStatus);
    }

    /**
     * Whether this login is the member of staff named under "Who will meet"
     * on the appointment - never a parent.
     */
    public function isMeetingStaff(?User $user, Appointment $appointment): bool
    {
        $staffId = $user?->staff?->id;

        return $user !== null
            && ! $this->parents->isParent($user)
            && $staffId !== null
            && $appointment->meet_staff_id !== null
            && (int) $appointment->meet_staff_id === (int) $staffId;
    }

    /**
     * The member of staff who met the parent marks the meeting done, from
     * the app's Assigned screen (2026-12-14). The work was given to them, so
     * no desk ability is needed - but only "done": "did not come" and the
     * visitor book stay with the desk. The same day rule as the desk's: a
     * confirmed appointment, on its day or after. Their note, if any, goes
     * into the history.
     */
    public function markDoneByMeetingStaff(User $staff, Appointment $appointment, ?string $note = null, ?string $seenStatus = null): Appointment
    {
        if (! $this->isMeetingStaff($staff, $appointment)) {
            throw new AuthorizationException(__('Only the member of staff who meets the parent can mark this done.'));
        }

        $note = trim((string) $note);

        if (mb_strlen($note) > 2000) {
            throw ValidationException::withMessages(['note' => __('Keep the note under 2000 letters.')]);
        }

        return $this->finish($staff, $appointment, false, false, $seenStatus, $note !== '' ? $note : null);
    }

    /** Whether the meeting may be marked done now: confirmed, and its day is today or before. */
    public function mayMarkDone(Appointment $appointment): bool
    {
        return $appointment->status === Appointment::CONFIRMED
            && ! $appointment->day()->gt(CarbonImmutable::today());
    }

    /** Marking done or did not come - the one writer for the desk and the meeting staff. */
    private function finish(User $staff, Appointment $appointment, bool $noShow, bool $toBook, ?string $seenStatus, ?string $note = null): Appointment
    {
        $saved = DB::transaction(function () use ($staff, $appointment, $noShow, $toBook, $seenStatus, $note) {
            $locked = $this->lock($appointment);
            $this->assertSeen($locked, $seenStatus);

            if ($locked->status === Appointment::WAITING) {
                throw ValidationException::withMessages(['status' => __('Confirm a time before marking it done.')]);
            }

            if ($locked->status !== Appointment::CONFIRMED) {
                throw $this->already($locked);
            }

            if ($locked->day()->gt(CarbonImmutable::today())) {
                throw ValidationException::withMessages(['status' => __('This appointment is on :date. Mark it on that day or after.', ['date' => $locked->day()->format('d/m/Y')])]);
            }

            $to = $noShow ? Appointment::NO_SHOW : Appointment::DONE;
            $visitorId = $toBook ? $this->writeVisit($locked, $staff) : null;

            $locked->update([
                'status' => $to,
                'visitor_id' => $visitorId ?? $locked->visitor_id,
                'decided_by' => $staff->id,
                'decided_at' => now(),
            ]);

            $lines = array_filter([$note, $visitorId ? __('Written in the visitor book.') : null]);
            $this->writeUpdate($locked, Appointment::CONFIRMED, $to, $lines !== [] ? implode("\n\n", $lines) : null, $staff);

            return $locked;
        });

        return $this->reload($saved);
    }

    // ------------------------------------------------------------ reminder

    /**
     * The morning of the day: every appointment confirmed for today whose
     * parent was not reminded yet gets one push, and is marked reminded
     * first - under a lock - so two runs at once remind nobody twice.
     *
     * @return int how many appointments were reminded
     */
    public function remindToday(): int
    {
        $ids = Appointment::query()
            ->where('status', Appointment::CONFIRMED)
            ->whereDate('confirmed_on', CarbonImmutable::today()->toDateString())
            ->whereNull('reminded_at')
            ->orderBy('confirmed_time')
            ->pluck('id');

        $sent = 0;

        foreach ($ids as $id) {
            $claimed = DB::transaction(function () use ($id) {
                $locked = Appointment::query()->whereKey($id)->lockForUpdate()->first();

                if (! $locked || $locked->status !== Appointment::CONFIRMED || $locked->reminded_at !== null) {
                    return null;
                }

                $locked->update(['reminded_at' => now()]);

                return $locked;
            });

            if ($claimed) {
                $claimed = $this->reload($claimed);
                Notification::send($this->parentUsers($claimed), new AppointmentReminder($claimed));
                $sent++;
            }
        }

        return $sent;
    }

    // ------------------------------------------------------------ who hears

    /**
     * Every active login holding frontdesk.appointments - read through
     * Abilities, so a role the school edited on Settings -> Permissions, a
     * person's own Login access and the licence all count. Never a parent,
     * never the person who acted.
     *
     * @return Collection<int, User>
     */
    public function deskUsers(?int $except = null): Collection
    {
        // A member of staff named to check appointments is the only one told.
        if ($handler = $this->handler()) {
            return $handler->id === $except ? collect() : collect([$handler]);
        }

        return User::query()
            ->whereNull('blocked_at')
            ->whereNotNull('role_id')
            ->with(['role', 'staff', 'guardian'])
            ->get()
            ->filter(fn (User $u) => $u->id !== $except && $this->isDesk($u))
            ->values();
    }

    /**
     * The parent logins an answer goes to: the one who asked; for an
     * appointment written in at the desk, every login of the family.
     *
     * @return Collection<int, User>
     */
    public function parentUsers(Appointment $appointment): Collection
    {
        if ($appointment->requested_by !== null) {
            return User::query()->whereKey($appointment->requested_by)->whereNull('blocked_at')->get();
        }

        $familyId = $appointment->student?->family_id;

        if (! $familyId) {
            return collect();
        }

        return User::query()
            ->whereNull('blocked_at')
            ->whereIn('id', Guardian::query()->where('family_id', $familyId)->whereNotNull('user_id')->pluck('user_id'))
            ->get();
    }

    /**
     * Take an appointment off the list. Soft-deleted, so it stays in the
     * records with its history; nobody is told - it is the school's own
     * tidying, not an answer to the parent (Decline is that).
     */
    public function remove(User $staff, Appointment $appointment): void
    {
        $this->authorizeDesk($staff, self::DELETE);

        DB::transaction(function () use ($staff, $appointment) {
            $locked = $this->lock($appointment);

            $this->writeUpdate($locked, $locked->status, $locked->status, __('Removed from the list.'), $staff);

            $locked->delete();
        });
    }

    /** Whether this login may remove appointments (the red Remove button). */
    public function mayRemove(?User $user): bool
    {
        return $user !== null && $this->isDesk($user) && Abilities::allows($user, self::DELETE);
    }

    // ------------------------------------------------------------ helpers

    private function assertParent(User $user): void
    {
        if (! $this->parents->isParent($user)) {
            throw new AuthorizationException(__('Only a parent can ask for an appointment from the app.'));
        }

        if (! Abilities::allows($user, self::ASK)) {
            throw new AuthorizationException(__('The school has not opened appointments to parents.'));
        }
    }

    private function authorizeDesk(User $user, string $ability): void
    {
        if (! $this->isDesk($user) || ! Abilities::allows($user, $ability)) {
            throw new AuthorizationException(__('You cannot change appointments. Ask the admin.'));
        }
    }

    /** Re-read the row under a lock, so two people acting at once cannot both win. */
    private function lock(Appointment $appointment): Appointment
    {
        /** @var Appointment */
        return Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
    }

    private function reload(Appointment $appointment): Appointment
    {
        /** @var Appointment */
        return Appointment::query()->with(self::WITH)->findOrFail($appointment->id);
    }

    /** The screen showed another status than the row now has: somebody acted meanwhile. */
    private function assertSeen(Appointment $locked, ?string $seen): void
    {
        if ($seen !== null && $seen !== '' && $seen !== $locked->status) {
            throw $this->already($locked);
        }
    }

    /** "Already confirmed by Rina Pal." - who moved it last, from its history. */
    private function already(Appointment $appointment): ValidationException
    {
        $name = AppointmentUpdate::query()
            ->where('appointment_id', $appointment->id)
            ->orderByDesc('id')
            ->value('user_name');

        $done = match ($appointment->status) {
            Appointment::WAITING => __('asked for'),
            Appointment::CONFIRMED => __('confirmed'),
            Appointment::DECLINED => __('declined'),
            Appointment::CANCELLED => __('cancelled'),
            Appointment::DONE => __('marked done'),
            Appointment::NO_SHOW => __('marked as did not come'),
            default => $appointment->status,
        };

        return ValidationException::withMessages(['status' => __('Already :status by :name.', [
            'status' => $done,
            'name' => $name ?: __('somebody else'),
        ])]);
    }

    private function writeUpdate(Appointment $appointment, ?string $from, string $to, ?string $note, ?User $user): void
    {
        AppointmentUpdate::create([
            'school_id' => $appointment->school_id,
            'appointment_id' => $appointment->id,
            'status_from' => $from,
            'status_to' => $to,
            'note' => $note !== null && $note !== '' ? mb_substr($note, 0, 2000) : null,
            'user_id' => $user?->id,
            'user_name' => $user ? mb_substr((string) $user->name, 0, 120) : null,
        ]);
    }

    /** The visit, written as the visitor book writes one. Returns its id. */
    private function writeVisit(Appointment $appointment, User $staff): int
    {
        $appointment->loadMissing(['guardian', 'student', 'meetWith']);
        $guardian = $appointment->guardian;
        $now = CarbonImmutable::now(VisitorService::TZ);
        $day = $appointment->day();
        $in = $appointment->confirmedHm() ?? $now->format('H:i');

        // Marked on its own day before the time given: they came early.
        if ($day->isToday() && $in > $now->format('H:i')) {
            $in = $now->format('H:i');
        }

        $mobile = preg_replace('/\D/', '', (string) $guardian?->mobile) ?? '';
        $purposes = $this->lookups->codes('visit_purpose', activeOnly: true);
        $purpose = in_array('PARENT_MEETING', $purposes, true) ? 'PARENT_MEETING' : ($this->lookups->firstMappedTo('visit_purpose', 'VISIT') ?? ($purposes[0] ?? 'OTHER'));

        // A parent, when the school still has a visitor type that works as one.
        $parentType = $this->lookups->firstMappedTo('visitor_type', VisitorService::PARENT);
        $parentType = in_array($parentType, $this->lookups->codes('visitor_type', activeOnly: true), true) ? $parentType : null;

        $visitor = app(VisitorService::class)->checkIn([
            'name' => $guardian?->name ?: __('Parent of :name', ['name' => $appointment->student?->fullName() ?? '']),
            'visitor_type' => $parentType,
            'mobile' => preg_match('/^[6-9][0-9]{9}$/', $mobile) === 1 ? $mobile : null,
            'people_count' => 1,
            'purpose' => $purpose,
            'meet_staff_id' => $appointment->meet_staff_id,
            'student_id' => $appointment->student_id,
            'visited_on' => $day->toDateString(),
            'in_time' => $in,
            'note' => mb_substr(__('Appointment: :with — :reason', [
                'with' => $appointment->meetWith?->name ?? '',
                'reason' => (string) $appointment->reason,
            ]), 0, 500),
        ], $staff);

        return (int) $visitor->id;
    }

    /**
     * Push and bell to the member of staff named under "Who will meet"
     * (owner, 2026-12-12) - not when they named themselves, nor when they
     * have no login.
     */
    private function tellMeetingStaff(Appointment $appointment, User $by, bool $moved = false): void
    {
        $login = $appointment->meet_staff_id ? Staff::query()->with('user')->find($appointment->meet_staff_id)?->user : null;

        if (! $login instanceof User || $login->is($by)) {
            return;
        }

        $login->notify(new AppointmentMeetingAssigned($appointment, $moved));
    }

    /**
     * The meetings this member of staff was named to and that are still to
     * come - confirmed, today or later - in day and time order. For their
     * dashboard.
     *
     * @return Collection<int, Appointment>
     */
    public function meetingsFor(User $user, int $limit = 5): Collection
    {
        $staffId = $user->staff?->id;

        if ($staffId === null) {
            return collect();
        }

        return Appointment::query()
            ->with(['student', 'slot'])
            ->where('meet_staff_id', $staffId)
            ->where('status', Appointment::CONFIRMED)
            ->whereDate('confirmed_on', '>=', today()->toDateString())
            ->orderBy('confirmed_on')
            ->orderBy('confirmed_time')
            ->limit($limit)
            ->get();
    }

    /** "12/11/2026, 10:30 AM" */
    private function when(Appointment $appointment): string
    {
        return trim($appointment->day()->format('d/m/Y').', '.$appointment->timeLabel(), ', ');
    }

    /**
     * Each child of the family, with their class this session.
     *
     * @return Collection<int, Student>
     */
    private function children(User $parent): Collection
    {
        return $this->parents->onStudents(Student::query(), $parent)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->orderBy('first_name')
            ->get();
    }

    /** @return list<array{id: int, code: string, name: string}> the active values of a list, in its order */
    /**
     * The reasons a desk may pick when declining, for the staff app's
     * Decline sheet (Settings -> Lists, appointment_decline_reason).
     *
     * @return list<array{id: int, code: string, name: string}>
     */
    public function declineReasons(): array
    {
        return $this->listOptions('appointment_decline_reason');
    }

    /** @return list<array{id: int, code: string, name: string}> */
    private function listOptions(string $type): array
    {
        $out = [];

        foreach ($this->lookups->options($type) as $code => $name) {
            $out[] = ['id' => (int) $this->lookups->id($type, (string) $code), 'code' => (string) $code, 'name' => (string) $name];
        }

        return $out;
    }

    /** An id that is an active value of the list, or a refusal on $field. */
    private function listId(string $type, mixed $value, string $field, string $missing): int
    {
        $id = is_numeric($value) ? (int) $value : 0;
        $code = $id > 0 ? $this->lookups->code($id) : null;

        if ($code === null || ! in_array($id, $this->lookups->idsOf($type), true)
            || ! in_array($code, $this->lookups->codes($type, activeOnly: true), true)) {
            throw ValidationException::withMessages([$field => $missing]);
        }

        return $id;
    }

    /**
     * The closed days between two dates: Sundays and every Holiday-list day.
     *
     * @return list<string> Y-m-d
     */
    public function closedDates(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $holidays = Holiday::query()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->pluck('date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->all();

        $closed = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            if ($day->isSunday() || in_array($day->toDateString(), $holidays, true)) {
                $closed[] = $day->toDateString();
            }
        }

        return $closed;
    }

    private function assertBookable(CarbonImmutable $day): void
    {
        $today = CarbonImmutable::today();
        $last = $today->addDays($this->daysAhead());

        if ($day->lt($today)) {
            throw ValidationException::withMessages(['asked_on' => __('Choose today or a later day.')]);
        }

        if ($day->gt($last)) {
            throw ValidationException::withMessages(['asked_on' => __('You can ask up to :days days ahead, until :date.', ['days' => $this->daysAhead(), 'date' => $last->format('d/m/Y')])]);
        }

        if ($this->closedDates($day, $day) !== []) {
            throw ValidationException::withMessages(['asked_on' => __('The school is closed on :date. Choose another day.', ['date' => $day->format('d/m/Y')])]);
        }
    }

    private function date(mixed $value, string $field, string $missing): CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages([$field => $missing]);
        }

        $value = trim($value);

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            $date = null;
        }

        // "2026-02-30" parses as 2 March; a date that does not read back the same is not a date.
        if (! $date || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([$field => __('Give the date as YYYY-MM-DD.')]);
        }

        return $date;
    }

    /** "10:30" (or "10:30:00") -> "10:30:00". */
    private function time(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            throw ValidationException::withMessages(['confirmed_time' => __('Write the time.')]);
        }

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $value, $m) !== 1) {
            throw ValidationException::withMessages(['confirmed_time' => __('Write the time like 10:30.')]);
        }

        return $m[1].':'.$m[2].':00';
    }

    private function staffId(mixed $value): ?int
    {
        if ($value === null || $value === '' || (int) $value === 0) {
            return null;
        }

        if (! Staff::query()->whereKey((int) $value)->exists()) {
            throw ValidationException::withMessages(['meet_staff_id' => __('Pick the person from the list.')]);
        }

        return (int) $value;
    }

    /** Trimmed text up to MAX_TEXT letters; $missing set means it is required. */
    private function text(mixed $value, string $field, ?string $missing): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        if ($text === '') {
            if ($missing !== null) {
                throw ValidationException::withMessages([$field => $missing]);
            }

            return null;
        }

        if (mb_strlen($text) > Appointment::MAX_TEXT) {
            throw ValidationException::withMessages([$field => __('Keep it under :max letters.', ['max' => Appointment::MAX_TEXT])]);
        }

        return $text;
    }

    private function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }
}
