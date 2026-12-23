<?php

namespace App\Services;

use App\Models\AdmissionEnquiry;
use App\Models\AdmissionEnquiryFollowUp;
use App\Models\Appointment;
use App\Models\FrontDesk\Complaint;
use App\Models\FrontDesk\ComplaintUpdate;
use App\Models\Staff;
use App\Models\User;
use App\Support\Access\ComplaintScope;
use App\Support\Access\TeachingScope;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Notifications\AssignedKinds;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The app's Assigned screen (GET /api/v1/assigned): the front-office work
 * given to one member of staff. The one place its rules live.
 *
 *   - **enquiries** where they are "Followed up by", still open
 *     (AdmissionEnquiry::OPEN), any session - an open enquiry is still work;
 *     the ones to call first (missed, then today) on top, no date last;
 *   - **appointments** where they are "Who will meet", waiting or confirmed,
 *     for today or later, by day and time;
 *   - **complaints** given to them, open or being worked on, newest first.
 *
 * The staff record behind a login is `staff.user_id`. A login without one
 * (or a parent's) has nothing given to it.
 */
class AssignedWorkService
{
    public const TABS = ['enquiries', 'appointments', 'complaints'];

    /** How much of a complaint the list shows. */
    public const DESCRIPTION_LIMIT = 300;

    /** The staff record behind this login, or null - never a parent's. */
    public function staffOf(?User $user): ?Staff
    {
        if (! $user instanceof User || app(TeachingScope::class)->isParent($user)) {
            return null;
        }

        return $user->staff;
    }

    /**
     * All three lists, as plain rows (the API contract) - empty for a login
     * without a staff record.
     *
     * @return array{enquiries: list<array<string, mixed>>, appointments: list<array<string, mixed>>, complaints: list<array<string, mixed>>}
     */
    public function lists(User $user): array
    {
        $staff = $this->staffOf($user);

        if ($staff === null) {
            return ['enquiries' => [], 'appointments' => [], 'complaints' => []];
        }

        $staffId = (int) $staff->id;

        return [
            'enquiries' => $this->enquiries($staffId)->values()->all(),
            'appointments' => $this->appointments($staffId)->values()->all(),
            'complaints' => $this->complaints($staffId)->values()->all(),
        ];
    }

    /**
     * @param  array{enquiries: list<mixed>, appointments: list<mixed>, complaints: list<mixed>}  $lists
     * @return array{enquiries: int, appointments: int, complaints: int}
     */
    public static function counts(array $lists): array
    {
        return [
            'enquiries' => count($lists['enquiries']),
            'appointments' => count($lists['appointments']),
            'complaints' => count($lists['complaints']),
        ];
    }

    /**
     * Mark this login's unread notifications about given work read - they
     * have opened the screen that lists it.
     */
    public function markSeen(User $user): int
    {
        return AssignedKinds::only($user->unreadNotifications())->update(['read_at' => now()]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function enquiries(int $staffId): Collection
    {
        $today = Carbon::today();

        $rows = AdmissionEnquiry::query()
            ->with('schoolClass')
            ->where('assigned_staff_id', $staffId)
            ->whereIn('status', AdmissionEnquiry::OPEN)
            // Dated first, earliest (most overdue) first; no date last.
            ->orderByRaw('next_follow_up_on IS NULL')
            ->orderBy('next_follow_up_on')
            ->orderByDesc('enquired_on')
            ->orderByDesc('id')
            ->get();

        // The latest talk of each, in one query.
        $talks = AdmissionEnquiryFollowUp::query()
            ->whereIn('admission_enquiry_id', $rows->modelKeys())
            ->orderByDesc('followed_on')
            ->orderByDesc('id')
            ->get(['admission_enquiry_id', 'followed_on', 'note'])
            ->unique('admission_enquiry_id')
            ->keyBy('admission_enquiry_id');

        return $rows->map(fn (AdmissionEnquiry $e) => $this->enquiryRow($e, $talks->get($e->id), $today));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function appointments(int $staffId): Collection
    {
        $today = Carbon::today();
        $day = $today->toDateString();

        return Appointment::query()
            ->with(['student.currentEnrollment.schoolClass', 'student.currentEnrollment.section', 'guardian', 'requester'])
            ->where('meet_staff_id', $staffId)
            ->whereIn('status', Appointment::OPEN)
            // The day it is for: the confirmed day once there is one, else the day asked.
            ->where(fn ($q) => $q->whereDate('confirmed_on', '>=', $day)
                ->orWhere(fn ($q) => $q->whereNull('confirmed_on')->whereDate('asked_on', '>=', $day)))
            ->get()
            ->sortBy(fn (Appointment $a) => $a->day()->toDateString().' '.($a->confirmedHm() ?? '99:99').' '.str_pad((string) $a->id, 10, '0', STR_PAD_LEFT))
            ->map(fn (Appointment $a) => $this->appointmentRow($a, $today));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function complaints(int $staffId): Collection
    {
        return Complaint::query()
            ->with('type')
            ->where('assigned_staff_id', $staffId)
            ->whereIn('status', Complaint::ACTIVE)
            ->orderByDesc('complained_on')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Complaint $c) => $this->complaintRow($c));
    }

    // ============================================================ one item

    /**
     * An enquiry given to this login's staff record, in any status, or null
     * (somebody else's, removed, or no staff record) - the caller says 404.
     */
    public function enquiry(User $user, int $id): ?AdmissionEnquiry
    {
        $staff = $this->staffOf($user);

        return $staff === null ? null : AdmissionEnquiry::query()
            ->with(['schoolClass', 'followUps.user'])
            ->where('assigned_staff_id', $staff->id)
            ->find($id);
    }

    /** An appointment where this login is "Who will meet", or null. */
    public function appointment(User $user, int $id): ?Appointment
    {
        $staff = $this->staffOf($user);

        return $staff === null ? null : Appointment::query()
            ->with(['student.currentEnrollment.schoolClass', 'student.currentEnrollment.section', 'guardian', 'requester'])
            ->where('meet_staff_id', $staff->id)
            ->find($id);
    }

    /** A complaint given to this login's staff record, or null. */
    public function complaint(User $user, int $id): ?Complaint
    {
        $staff = $this->staffOf($user);

        return $staff === null ? null : Complaint::query()
            ->with(['type', 'source', 'updates'])
            ->where('assigned_staff_id', $staff->id)
            ->find($id);
    }

    /**
     * GET /assigned/enquiries/{id}: the list row, the rest of the enquiry,
     * its talks newest first, and the choices for a new follow up.
     *
     * @return array{data: array<string, mixed>, options: array<string, list<array<string, mixed>>>}
     */
    public function enquiryDetail(AdmissionEnquiry $enquiry): array
    {
        $lookups = app(LookupCatalogue::class);
        $talks = $enquiry->followUps;

        $followUps = $talks->map(fn (AdmissionEnquiryFollowUp $f) => [
            'id' => (int) $f->id,
            'followed_on' => $f->getAttribute('followed_on')?->toDateString(),
            'mode_label' => $lookups->label($this->intOrNull($f->getAttribute('mode_id'))),
            'note' => $f->getAttribute('note'),
            'status_from_label' => $f->status_from !== null ? AdmissionEnquiry::statusLabel($f->status_from) : null,
            'status_to_label' => $f->status_to !== null ? AdmissionEnquiry::statusLabel($f->status_to) : null,
            'next_follow_up_on' => $f->getAttribute('next_follow_up_on')?->toDateString(),
            'by' => $f->user?->name,
        ])->values()->all();

        $data = [...$this->enquiryRow($enquiry, $talks->first(), Carbon::today()),
            'email' => $enquiry->getAttribute('email'),
            'address' => $enquiry->getAttribute('address'),
            'children_count' => (int) ($enquiry->getAttribute('children_count') ?? 1),
            'source_label' => $lookups->label($this->intOrNull($enquiry->getAttribute('source_id'))),
            'reference_label' => $lookups->label($this->intOrNull($enquiry->getAttribute('reference_id'))),
            'follow_ups' => $followUps,
            'can_follow_up' => $enquiry->status !== AdmissionEnquiry::ADMISSION,
        ];

        return [
            'data' => $data,
            'options' => [
                'modes' => $this->lookupOptions('followup_mode'),
                'statuses' => array_map(fn (string $s) => ['code' => $s, 'label' => AdmissionEnquiry::statusLabel($s)], AdmissionEnquiry::CHOOSABLE),
                'reject_reasons' => array_map(fn (array $o) => $o + [
                    'needs_note' => $lookups->mapsTo('enquiry_reject_reason', $o['code']) === 'OTHER',
                ], $this->lookupOptions('enquiry_reject_reason')),
            ],
        ];
    }

    /**
     * GET /assigned/appointments/{id}: the list row and the rest of it.
     * `can_mark_done` is AppointmentService's own rule for marking done:
     * confirmed, and its day is today or before.
     *
     * @return array<string, mixed>
     */
    public function appointmentDetail(Appointment $appointment): array
    {
        $reason = trim((string) $appointment->reason);
        $mobile = $appointment->guardian?->getAttribute('mobile');

        return [...$this->appointmentRow($appointment, Carbon::today()),
            'parent_mobile' => filled($mobile) ? (string) $mobile : null,
            'reason' => $reason !== '' ? $reason : null,
            'admission_no' => $appointment->student?->getAttribute('admission_no'),
            // What the desk wrote to the parent when it confirmed or moved it.
            'desk_note' => filled($appointment->note_to_parent) ? $appointment->note_to_parent : null,
            'can_mark_done' => app(AppointmentService::class)->mayMarkDone($appointment),
        ];
    }

    /**
     * GET /assigned/complaints/{id}: the list row, the whole complaint, its
     * history newest first, and the statuses this login may move it to
     * (ComplaintScope's rules, the same ComplaintService::update applies).
     *
     * @return array{data: array<string, mixed>, options: array{statuses: list<array{code: string, label: string}>}}
     */
    public function complaintDetail(User $user, Complaint $complaint): array
    {
        $scope = app(ComplaintScope::class);
        $canUpdate = $scope->mayUpdate($user, $complaint);
        $canResolve = $scope->mayResolve($user, $complaint);
        $final = [Complaint::RESOLVED, Complaint::CLOSED];
        $from = (string) $complaint->status;

        $statuses = [];

        if ($canUpdate) {
            foreach (Complaint::STATUSES as $to) {
                // A move into or out of solved / closed needs the resolve right.
                if ($to === $from || (! $canResolve && (in_array($to, $final, true) || in_array($from, $final, true)))) {
                    continue;
                }

                $statuses[] = ['code' => $to, 'label' => Complaint::statusLabel($to)];
            }
        }

        $mobile = $complaint->getAttribute('mobile');

        // The full description replaces the list's shortened one.
        $data = [...$this->complaintRow($complaint),
            'description' => (string) $complaint->getAttribute('description'),
            'complainant_mobile' => filled($mobile) ? (string) $mobile : null,
            'source_label' => $complaint->source?->name,
            'updates' => $complaint->updates->map(fn (ComplaintUpdate $u) => [
                'id' => (int) $u->id,
                'at' => $u->getAttribute('created_at')?->format('Y-m-d H:i'),
                'by' => $u->getAttribute('user_name'),
                'note' => $u->getAttribute('note'),
                'status_from_label' => filled($u->getAttribute('status_from')) ? Complaint::statusLabel((string) $u->getAttribute('status_from')) : null,
                'status_to_label' => filled($u->getAttribute('status_to')) ? Complaint::statusLabel((string) $u->getAttribute('status_to')) : null,
            ])->values()->all(),
            'can_update' => $canUpdate,
            'can_resolve' => $canResolve,
        ];

        return ['data' => $data, 'options' => ['statuses' => $statuses]];
    }

    // ============================================================== rows

    /** @return array<string, mixed> one enquiry as the list shows it */
    private function enquiryRow(AdmissionEnquiry $e, ?AdmissionEnquiryFollowUp $talk, Carbon $today): array
    {
        $next = $e->next_follow_up_on;
        $talkOn = $talk?->getAttribute('followed_on');
        $note = trim((string) ($talk?->getAttribute('note') ?? '')) ?: trim((string) $e->getAttribute('note'));

        return [
            'id' => (int) $e->id,
            'child_name' => $e->child_name,
            'guardian_name' => $e->guardian_name,
            'mobile' => $e->mobile,
            'class_name' => $e->schoolClass?->name,
            'status' => $e->status,
            'status_label' => AdmissionEnquiry::statusLabel($e->status),
            'enquired_on' => $e->enquired_on?->toDateString(),
            'next_follow_up_on' => $next?->toDateString(),
            'due' => match (true) {
                $next === null => null,
                $next->isSameDay($today) => 'today',
                $next->lt($today) => 'late',
                default => null,
            },
            'last_talk_on' => $talkOn ? Carbon::parse($talkOn)->toDateString() : null,
            'note' => $note !== '' ? mb_strimwidth($note, 0, self::DESCRIPTION_LIMIT, '…') : null,
        ];
    }

    /** @return array<string, mixed> one appointment as the list shows it */
    private function appointmentRow(Appointment $a, Carbon $today): array
    {
        $label = $a->student?->currentEnrollment?->classLabel();
        $reason = trim((string) $a->reason);

        return [
            'id' => (int) $a->id,
            'parent_name' => $a->guardian?->name ?? $a->requester?->name,
            'student_name' => $a->student?->fullName(),
            'class_label' => $label !== null && $label !== '—' ? $label : null,
            'date' => $a->day()->toDateString(),
            'time' => $a->confirmedHm(),
            'status' => $a->status,
            'status_label' => Appointment::statusLabel($a->status),
            'purpose' => $reason !== '' ? mb_strimwidth($reason, 0, self::DESCRIPTION_LIMIT, '…') : null,
            'is_today' => $a->day()->isSameDay($today),
        ];
    }

    /** @return array<string, mixed> one complaint as the list shows it */
    private function complaintRow(Complaint $c): array
    {
        return [
            'id' => (int) $c->id,
            'complainant_name' => $c->getAttribute('complainant_name'),
            'type_label' => $c->type?->name,
            'status' => $c->status,
            'status_label' => Complaint::statusLabel($c->status),
            'complained_on' => $c->complained_on?->toDateString(),
            'description' => mb_strimwidth((string) $c->getAttribute('description'), 0, self::DESCRIPTION_LIMIT, '…'),
        ];
    }

    /** @return list<array{code: string, label: string}> a school list, active values, in order */
    private function lookupOptions(string $type): array
    {
        $options = [];

        foreach (app(LookupCatalogue::class)->options($type) as $code => $label) {
            $options[] = ['code' => (string) $code, 'label' => $label];
        }

        return $options;
    }

    private function intOrNull(mixed $value): ?int
    {
        return $value !== null && $value !== '' ? (int) $value : null;
    }
}
