<?php

namespace App\Services\StaffLocation;

use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffLocationEvent;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\StaffAttendancePushService;
use App\Services\StaffFace\FaceKioskService;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Staff attendance by location: the in / out events the staff app sends
 * (staff-location-attendance-plan.md §7.2, contract §3).
 *
 * Every event is logged (staff_location_events), accepted or not. Whose it
 * is comes only from the login; the app never names a staff member. After
 * each accepted event **the day is rebuilt from its accepted events, ordered
 * by event_time**, so an event sent late (no internet) lands in its right
 * place: check_in = the first in, check_out = the last out when the day's
 * last event is an out. A day marked by hand (source manual, import,
 * biometric) is never rebuilt - the event is only logged. A manual mark
 * always wins.
 *
 * With the method Both (staff-face-kiosk-contract.md 3) an accepted event is
 * only logged: the face kiosk decides the day. With By face the events are
 * refused as if the switch were off.
 */
class StaffLocationEventService
{
    /** Staff statuses that may be marked at all. */
    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AttendanceService $attendance,
    ) {}

    /**
     * Record a batch of events (the app's offline queue, oldest first), one
     * result per event in the order sent. Each event runs in its own
     * transaction, so one refused event never undoes another.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array{nonce: string, result: string, reason: ?string}>
     */
    public function record(User $user, array $events, ?string $ip): array
    {
        $settings = StaffLocationSetting::current();
        $school = $this->context->school();
        $staff = $user->staff;

        $results = [];
        foreach ($events as $event) {
            $results[] = $this->one($user, $staff, $school, $settings, $event, $ip);
        }

        return $results;
    }

    /**
     * What the staff app needs to watch the school area today
     * (contract §4.1): the switch, the point, the distances, today's working
     * window and the server's clock. The window is the whole day: an in
     * after school end is ignored here, not on the phone, so an out after
     * school end (staying late) still reaches the server.
     *
     * @return array<string, mixed>
     */
    public function config(User $user): array
    {
        $settings = StaffLocationSetting::current();
        $school = $this->context->school();
        $now = Carbon::now();
        $closed = $this->attendance->closedReason($now, Holiday::APPLIES_STAFF);
        $hasPoint = $school !== null && SchoolGeo::hasPoint($school);

        return [
            // Off when the school takes attendance by face only
            // (staff-face-kiosk-contract.md 3): the app then sends nothing.
            'enabled' => $settings->usesLocation() && $hasPoint,
            'location_set' => $hasPoint,
            'school_latitude' => $hasPoint ? (float) $school->latitude : null,
            'school_longitude' => $hasPoint ? (float) $school->longitude : null,
            'allowed_distance_m' => $settings->allowed_distance_m,
            'exit_buffer_m' => $settings->exit_buffer_m,
            'out_after_minutes' => $settings->out_after_minutes,
            'window_start' => '00:00',
            'window_end' => '23:59',
            'school_start' => StaffLocationSetting::hm($settings->school_start_time),
            'school_end' => StaffLocationSetting::hm($settings->school_end_time),
            'server_time' => $now->toIso8601String(),
            'is_staff' => $user->staff !== null,
            'closed_today' => $closed !== null,
            'closed_reason' => $closed,
        ];
    }

    /**
     * One staff member's month for My attendance (contract §4.3): every day
     * of the month with its status, times, marks and the day's accepted in /
     * out list, and the month's totals.
     *
     * @return array<string, mixed>
     */
    public function month(Staff $staff, CarbonInterface $month): array
    {
        $start = Carbon::instance($month)->startOfMonth()->startOfDay();
        $end = $start->copy()->endOfMonth();

        $marks = StaffAttendance::query()
            ->where('staff_id', $staff->id)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->keyBy(fn (StaffAttendance $a) => $a->date->toDateString());

        $events = StaffLocationEvent::query()
            ->where('staff_id', $staff->id)
            ->where('result', StaffLocationEvent::RESULT_ACCEPTED)
            ->whereBetween('event_time', [$start, $end->copy()->endOfDay()])
            ->orderBy('event_time')->orderBy('id')
            ->get(['kind', 'event_time', 'sent_late'])
            ->groupBy(fn (StaffLocationEvent $e) => $e->event_time->toDateString());

        $settings = StaffLocationSetting::current();
        $totals = array_fill_keys([Status::PRESENT, Status::LATE, Status::HALF_DAY, Status::LEAVE, Status::PREP_LEAVE, Status::ON_DUTY, Status::ABSENT], 0);
        $days = [];

        foreach ($this->attendance->monthDays($start->year, $start->month, Holiday::APPLIES_STAFF) as $info) {
            $key = $info['date']->toDateString();
            $mark = $marks->get($key);

            if ($mark && isset($totals[$mark->status])) {
                $totals[$mark->status]++;
            }

            $days[] = [
                'date' => $key,
                'status' => $mark?->status,
                'status_label' => $mark ? Status::label($mark->status) : null,
                'check_in' => $mark?->checkIn(),
                'check_out' => $mark?->checkOut(),
                'check_out_auto' => (bool) $mark?->check_out_auto,
                'check_in_sent_late' => (bool) $mark?->check_in_sent_late,
                'check_out_sent_late' => (bool) $mark?->check_out_sent_late,
                'source' => $mark?->source,
                ...$settings->timeBadges($mark),
                'closed' => $info['closed'],
                'events' => $events->get($key, collect())->map(fn (StaffLocationEvent $e) => [
                    'kind' => $e->kind,
                    'time' => $e->event_time->format('H:i'),
                    'sent_late' => $e->sent_late,
                ])->values()->all(),
            ];
        }

        return [
            'month' => $start->format('Y-m'),
            'staff' => ['id' => $staff->id, 'name' => $staff->fullName()],
            'days' => $days,
            'totals' => $totals,
        ];
    }

    /**
     * Today as the app shows it: status, first in, last out, whether the
     * phone is inside, and a line ready to show.
     *
     * @return array{status: ?string, status_label: ?string, check_in: ?string, check_out: ?string, early_in: bool, early_out: bool, late_out: bool, inside: bool, message: string}
     */
    public function today(?Staff $staff): array
    {
        $empty = ['status' => null, 'status_label' => null, 'check_in' => null, 'check_out' => null, 'early_in' => false, 'early_out' => false, 'late_out' => false, 'inside' => false];

        if ($staff === null) {
            return $empty + ['message' => __('This account is not linked to a staff record.')];
        }

        $today = Carbon::today();
        $day = StaffAttendance::query()->where('staff_id', $staff->id)->where('date', $today->toDateString())->first();
        $last = StaffLocationEvent::query()
            ->where('staff_id', $staff->id)
            ->where('result', StaffLocationEvent::RESULT_ACCEPTED)
            ->whereBetween('event_time', [$today->copy()->startOfDay(), $today->copy()->endOfDay()])
            ->orderByDesc('event_time')->orderByDesc('id')
            ->first();

        $inside = $last !== null && $last->kind === StaffLocationEvent::KIND_IN && ! ($day?->check_out_auto);
        $label = $day ? Status::label($day->status) : null;

        $message = match (true) {
            $day === null && ($closed = $this->attendance->closedReason($today, Holiday::APPLIES_STAFF)) !== null => $closed,
            $day === null => __('Not marked in yet today'),
            $day->source === StaffAttendance::SOURCE_FACE && $day->checkOut() !== null => __('Out at :time (face) · :status', ['time' => $day->checkOut(), 'status' => $label]),
            $day->source === StaffAttendance::SOURCE_FACE => __('In at :time (face) · :status', ['time' => $day->checkIn(), 'status' => $label]),
            $day->source !== StaffAttendance::SOURCE_LOCATION => __('Marked by the school: :status', ['status' => $label]),
            $inside => __('In since :time · :status', ['time' => $last->event_time->format('H:i'), 'status' => $label]),
            $day->checkOut() !== null => __('Out at :time · :status', ['time' => $day->checkOut(), 'status' => $label]),
            default => __('Outside school · :status', ['status' => $label]),
        };

        return [
            'status' => $day?->status,
            'status_label' => $label,
            'check_in' => $day?->checkIn(),
            'check_out' => $day?->checkOut(),
            ...StaffLocationSetting::current()->timeBadges($day),
            'inside' => $inside,
            'message' => $message,
        ];
    }

    /**
     * Close the location days still "in" (staff-location-attendance-plan.md
     * §7.4 point 1): check_out = school end time (or the last in, when that is
     * later), check_out_auto = 1. Today's days only once the school end + 30
     * minutes has passed; earlier days always. A real out sent later replaces
     * the automatic time (rebuild()).
     *
     * @return int days closed
     */
    public function autoCheckOut(?CarbonInterface $now = null): int
    {
        $now = Carbon::instance($now ?? now());
        $settings = StaffLocationSetting::current();
        $todayDone = $now->greaterThanOrEqualTo($settings->timeOn($now, $settings->school_end_time)->addMinutes(30));

        $days = StaffAttendance::query()
            ->where('source', StaffAttendance::SOURCE_LOCATION)
            ->whereNotNull('check_in')
            ->whereNull('check_out')
            ->where('date', $todayDone ? '<=' : '<', $now->toDateString())
            ->get();

        $closed = 0;
        foreach ($days as $day) {
            DB::transaction(function () use ($day, $settings, &$closed) {
                $locked = StaffAttendance::query()->whereKey($day->id)->lockForUpdate()->first();

                if ($locked === null || $locked->source !== StaffAttendance::SOURCE_LOCATION || $locked->check_out !== null) {
                    return;
                }

                $end = substr($settings->school_end_time, 0, 8);
                $lastIn = (string) StaffLocationEvent::query()
                    ->where('staff_attendance_id', $locked->id)
                    ->where('result', StaffLocationEvent::RESULT_ACCEPTED)
                    ->where('kind', StaffLocationEvent::KIND_IN)
                    ->max('event_time');
                $lastInTime = $lastIn !== '' ? Carbon::parse($lastIn)->format('H:i:s') : null;

                $locked->update([
                    'check_out' => $lastInTime !== null && $lastInTime > $end ? $lastInTime : $end,
                    'check_out_auto' => true,
                    'check_out_sent_late' => false,
                ]);
                $closed++;
            });
        }

        // Face days still "in" are closed the same way (staff-face-kiosk-contract.md 3).
        return $closed + app(FaceKioskService::class)->autoCheckOut($now);
    }

    /**
     * Clear latitude, longitude, accuracy and distance from log rows older
     * than keep_location_days (§7.4 point 3). Times, phone and IP stay.
     *
     * @return int rows cleared
     */
    public function prune(?CarbonInterface $now = null): int
    {
        $settings = StaffLocationSetting::current();
        $before = Carbon::instance($now ?? now())->startOfDay()->subDays(max(1, $settings->keep_location_days));

        return StaffLocationEvent::query()
            ->where('event_time', '<', $before)
            ->where(fn ($q) => $q->whereNotNull('latitude')->orWhereNotNull('longitude')->orWhereNotNull('accuracy_m')->orWhereNotNull('distance_m'))
            ->update(['latitude' => null, 'longitude' => null, 'accuracy_m' => null, 'distance_m' => null]);
    }

    // ------------------------------------------------------------ one event

    /**
     * @param  array<string, mixed>  $event
     * @return array{nonce: string, result: string, reason: ?string}
     */
    private function one(User $user, ?Staff $staff, ?School $school, StaffLocationSetting $settings, array $event, ?string $ip): array
    {
        $nonce = (string) ($event['nonce'] ?? '');

        if ($earlier = $this->earlier($nonce, $user)) {
            return $earlier;
        }

        // No staff record: there is nobody to log it against (staff_id).
        if ($staff === null) {
            return $this->result($nonce, StaffLocationEvent::RESULT_REFUSED, __('This account is not linked to a staff record.'));
        }

        $receivedAt = Carbon::now();
        $phoneTime = Carbon::parse((string) $event['event_time'])->setTimezone((string) config('app.timezone'));
        $isOut = ($event['kind'] ?? null) === StaffLocationEvent::KIND_OUT;
        // An out is sent only after the phone has stayed outside for
        // out_after_minutes, and carries the time of its first reading
        // outside, so it normally arrives that much later: it is on time
        // within out_after_minutes + 120 s. An in within 120 s.
        $allowed = StaffLocationSetting::LATE_AFTER_SECONDS + ($isOut ? $settings->out_after_minutes * 60 : 0);
        $sentLate = $receivedAt->getTimestamp() - $phoneTime->getTimestamp() > $allowed;
        // An in on time: the server's clock. An out on time: the phone's
        // crossing time (never later than now). Sent late: the phone's,
        // within the limits in refusal().
        $eventTime = match (true) {
            $sentLate => $phoneTime,
            $isOut => $phoneTime->lessThan($receivedAt) ? $phoneTime : $receivedAt->copy(),
            default => $receivedAt->copy(),
        };

        $lat = isset($event['latitude']) ? (float) $event['latitude'] : null;
        $lng = isset($event['longitude']) ? (float) $event['longitude'] : null;
        $accuracy = isset($event['accuracy_m']) ? (float) $event['accuracy_m'] : null;
        $distance = ($school && $lat !== null && $lng !== null) ? SchoolGeo::distanceM($school, $lat, $lng) : null;
        $kind = (string) $event['kind'];
        $deviceId = $this->cut($event['device_id'] ?? null, 100);

        $row = [
            'school_id' => $staff->school_id,
            'academic_session_id' => $this->context->sessionId(),
            'staff_id' => $staff->id,
            'user_id' => $user->id,
            'kind' => $kind,
            'event_time' => $eventTime,
            'received_at' => $receivedAt,
            'sent_late' => $sentLate,
            'latitude' => $lat,
            'longitude' => $lng,
            'accuracy_m' => $accuracy,
            'distance_m' => $distance,
            'is_mock_location' => (bool) ($event['is_mock_location'] ?? false),
            'device_model' => $this->cut($event['device_model'] ?? null, 100),
            'os_version' => $this->cut($event['os_version'] ?? null, 50),
            'app_version' => $this->cut($event['app_version'] ?? null, 30),
            'device_id' => $deviceId,
            'ip_address' => $this->cut($ip, 45),
            'source' => (string) ($event['source'] ?? StaffLocationEvent::SOURCE_GEOFENCE),
            'nonce' => $nonce,
        ];

        $date = $eventTime->copy()->startOfDay();
        $leave = null;

        [$result, $reason] = $this->refusal($staff, $school, $settings, $row, $phoneTime, $sentLate, $receivedAt, $user, $deviceId)
            ?? $this->ignoral($staff, $settings, $row, $date, $leave)
            ?? [StaffLocationEvent::RESULT_ACCEPTED, null];

        try {
            if ($result !== StaffLocationEvent::RESULT_ACCEPTED) {
                $dayId = StaffAttendance::query()->where('staff_id', $staff->id)->where('date', $date->toDateString())->value('id');
                StaffLocationEvent::query()->create($row + ['result' => $result, 'reason' => $reason, 'staff_attendance_id' => $dayId]);

                return $this->result($nonce, $result, $reason);
            }

            $reason = DB::transaction(fn () => $this->accept($staff, $settings, $row, $date, $leave));
        } catch (QueryException $e) {
            // The same nonce saved a moment ago by a parallel retry.
            if ($earlier = $this->earlier($nonce, $user)) {
                return $earlier;
            }

            throw $e;
        }

        return $this->result($nonce, StaffLocationEvent::RESULT_ACCEPTED, $reason);
    }

    /**
     * Refused, and logged: switch off, no school point, not on roll, mock
     * location, weak reading, or a late time outside the limits (§7.3 point 3).
     *
     * @param  array<string, mixed>  $row
     * @return array{0: string, 1: string}|null
     */
    private function refusal(Staff $staff, ?School $school, StaffLocationSetting $settings, array $row, Carbon $phoneTime, bool $sentLate, Carbon $receivedAt, User $user, ?string $deviceId): ?array
    {
        $refused = fn (string $reason) => [StaffLocationEvent::RESULT_REFUSED, $reason];

        // Off, or the school takes attendance by face only (staff-face-kiosk-contract.md 3).
        if (! $settings->usesLocation()) {
            return $refused(__('Attendance by location is switched off for the school.'));
        }

        if ($school === null || ! SchoolGeo::hasPoint($school)) {
            return $refused(__('The school’s location is not set.'));
        }

        if (! in_array($staff->status, self::ON_ROLL, true)) {
            return $refused(__('This staff member is not on the roll.'));
        }

        if ($row['is_mock_location']) {
            return $refused(__('A fake (mock) location was used.'));
        }

        if ($row['accuracy_m'] === null || $row['accuracy_m'] > StaffLocationSetting::MAX_ACCURACY_M) {
            return $refused(__('The location reading was too weak (accuracy worse than :m m).', ['m' => StaffLocationSetting::MAX_ACCURACY_M]));
        }

        if ($row['latitude'] === null || $row['longitude'] === null) {
            return $refused(__('The event had no location.'));
        }

        if ($sentLate) {
            if ($phoneTime->lessThan($receivedAt->copy()->subDays(StaffLocationSetting::MAX_LATE_DAYS))) {
                return $refused(__('The event is more than :days days old.', ['days' => StaffLocationSetting::MAX_LATE_DAYS]));
            }

            // Not before the phone's last known good server time: the last
            // on-time event this phone sent. The app sends its queue oldest
            // first, before any new reading, so a queued time earlier than
            // that means the phone's clock was set back.
            if ($deviceId !== null) {
                $lastGood = StaffLocationEvent::query()
                    ->where('user_id', $user->id)
                    ->where('device_id', $deviceId)
                    ->where('sent_late', false)
                    ->max('received_at');

                if ($lastGood !== null && $phoneTime->lessThan(Carbon::parse((string) $lastGood))) {
                    return $refused(__('The event time is before this phone’s last event sent on time. Check the phone’s clock.'));
                }
            }
        }

        return null;
    }

    /**
     * Ignored, and logged: an in after school end, an out after school end
     * with no in before it since the last out (the phone of a staff member
     * living near the school), a closed day, approved leave, an in from
     * outside the area, an out from still inside it.
     *
     * An approved **half-day** leave does not stop the day: the staff member
     * is expected in for half of it, so the event is accepted and the day is
     * Half day whatever the time (rebuild()).
     *
     * @param  array<string, mixed>  $row
     * @return array{0: string, 1: string}|null
     */
    private function ignoral(Staff $staff, StaffLocationSetting $settings, array $row, Carbon $date, ?LeaveRequest &$leave): ?array
    {
        $ignored = fn (string $reason) => [StaffLocationEvent::RESULT_IGNORED, $reason];

        [$from, $to] = $settings->windowFor($date);
        $isIn = $row['kind'] === StaffLocationEvent::KIND_IN;
        if ($isIn && ($row['event_time']->lessThan($from) || $row['event_time']->greaterThan($to))) {
            return $ignored(__('An in after school end time (:to) is not counted.', ['to' => $to->format('H:i')]));
        }

        if (! $isIn && $row['event_time']->greaterThan($to) && ! $this->insideBefore($staff, $row['event_time'], $date)) {
            return $ignored(__('An out after school end time (:to) with no in before it is not counted.', ['to' => $to->format('H:i')]));
        }

        if ($closed = $this->attendance->markingRefusal($date, Holiday::APPLIES_STAFF)) {
            return $ignored($closed);
        }

        $leave = app(LeaveService::class)->onLeaveOn($date)[$staff->id] ?? null;
        if ($leave !== null && ! $leave->half_day) {
            return $ignored(__('On approved leave that day.'));
        }

        if ($leave === null && $staff->status === 'ON_LEAVE') {
            return $ignored(__('On leave (staff status).'));
        }

        $allowed = $settings->allowed_distance_m;
        if ($row['kind'] === StaffLocationEvent::KIND_IN && $row['distance_m'] > $allowed) {
            return $ignored(__('Outside the school area (:d m away, allowed :a m).', ['d' => $row['distance_m'], 'a' => $allowed]));
        }

        if ($row['kind'] === StaffLocationEvent::KIND_OUT && $row['distance_m'] <= $allowed + $settings->exit_buffer_m) {
            return $ignored(__('Still inside the school area (:d m away).', ['d' => $row['distance_m']]));
        }

        return null;
    }

    /** The day's last accepted event before that time is an in. */
    private function insideBefore(Staff $staff, Carbon $time, Carbon $date): bool
    {
        return StaffLocationEvent::query()
            ->where('staff_id', $staff->id)
            ->where('result', StaffLocationEvent::RESULT_ACCEPTED)
            ->whereBetween('event_time', [$date->copy()->startOfDay(), $time])
            ->orderByDesc('event_time')->orderByDesc('id')
            ->value('kind') === StaffLocationEvent::KIND_IN;
    }

    /**
     * Save an accepted event and rebuild its day, under a lock on the staff
     * member so two events at the same moment never make two rows. Returns
     * the reason to show, if any.
     *
     * @param  array<string, mixed>  $row
     */
    private function accept(Staff $staff, StaffLocationSetting $settings, array $row, Carbon $date, ?LeaveRequest $leave): ?string
    {
        Staff::query()->whereKey($staff->id)->lockForUpdate()->first();

        $day = StaffAttendance::query()
            ->where('staff_id', $staff->id)
            ->where('date', $date->toDateString())
            ->lockForUpdate()
            ->first();

        // Both (staff-face-kiosk-contract.md 3): the face decides the day; the
        // phone's in / out is kept as a record and never builds or changes it.
        if (! $settings->locationMarksDays()) {
            $reason = __('Face attendance decides the day; this is only logged.');
            StaffLocationEvent::query()->create($row + ['result' => StaffLocationEvent::RESULT_ACCEPTED, 'reason' => $reason, 'staff_attendance_id' => $day?->id]);

            return $reason;
        }

        StaffLocationEvent::query()->create($row + ['result' => StaffLocationEvent::RESULT_ACCEPTED, 'staff_attendance_id' => $day?->id]);

        if ($day !== null && $day->source !== StaffAttendance::SOURCE_LOCATION) {
            return __('The day was marked by the school, so this is only logged.');
        }

        $this->rebuild($staff, $settings, $date, $day, $leave);

        return null;
    }

    /**
     * The day from its accepted events, ordered by event_time. Nothing is
     * made until there is an in; an out on its own waits in the log for one.
     */
    private function rebuild(Staff $staff, StaffLocationSetting $settings, Carbon $date, ?StaffAttendance $day, ?LeaveRequest $leave): void
    {
        $range = [$date->copy()->startOfDay(), $date->copy()->endOfDay()];

        $events = StaffLocationEvent::query()
            ->where('staff_id', $staff->id)
            ->where('result', StaffLocationEvent::RESULT_ACCEPTED)
            ->whereBetween('event_time', $range)
            ->orderBy('event_time')->orderBy('id')
            ->get();

        $firstIn = $events->firstWhere('kind', StaffLocationEvent::KIND_IN);
        if ($firstIn === null) {
            return;
        }

        $last = $events->last();
        $lastOut = $last->kind === StaffLocationEvent::KIND_OUT ? $last : null;

        $checkOut = $lastOut?->event_time->format('H:i:s');
        $auto = false;
        $outLate = (bool) $lastOut?->sent_late;

        // Closed by the auto check-out, and the day's last event is an in
        // from before that time (sent late): the automatic time stands.
        if ($lastOut === null && $day?->check_out_auto && $day->check_out !== null
            && $last->event_time->format('H:i:s') <= $day->check_out) {
            $checkOut = $day->check_out;
            $auto = true;
        }

        $status = $leave?->half_day
            ? Status::HALF_DAY
            : StaffDayStatus::afterCheckOut(StaffDayStatus::forCheckIn($firstIn->event_time, $settings), $lastOut?->event_time, $settings);

        $values = [
            'status' => $status,
            'check_in' => $firstIn->event_time->format('H:i:s'),
            'check_out' => $checkOut,
            'check_out_auto' => $auto,
            'check_in_sent_late' => $firstIn->sent_late,
            'check_out_sent_late' => $checkOut !== null && ! $auto && $outLate,
            'source' => StaffAttendance::SOURCE_LOCATION,
        ];

        if ($day === null) {
            $day = StaffAttendance::query()->create($values + [
                'school_id' => $staff->school_id,
                'academic_session_id' => $this->context->sessionId(),
                'staff_id' => $staff->id,
                'date' => $date->toDateString(),
                'marked_by' => null,
            ]);

            // The day's first in by location: the staff member's push and
            // the principal's (owner, 2026-12-15). Later crossings send none.
            app(StaffAttendancePushService::class)->marked($staff, 'in', $firstIn->event_time, true);
        } else {
            $day->update($values);
        }

        // Every log row of the day points at it, those made before it too.
        StaffLocationEvent::query()
            ->where('staff_id', $staff->id)
            ->whereBetween('event_time', $range)
            ->whereNull('staff_attendance_id')
            ->update(['staff_attendance_id' => $day->id]);
    }

    /**
     * The result saved for a nonce already seen, so a retry gets the same
     * answer. Another login's nonce is never echoed back.
     *
     * @return array{nonce: string, result: string, reason: ?string}|null
     */
    private function earlier(string $nonce, User $user): ?array
    {
        // scope-exempt: the nonce is unique across schools, so the lookup must be too.
        $found = StaffLocationEvent::withoutGlobalScopes()->where('nonce', $nonce)->first(['user_id', 'result', 'reason']);

        if ($found === null) {
            return null;
        }

        if ((int) $found->user_id !== (int) $user->id) {
            return $this->result($nonce, StaffLocationEvent::RESULT_REFUSED, __('This event id (nonce) was already used.'));
        }

        return $this->result($nonce, $found->result, $found->reason);
    }

    /** @return array{nonce: string, result: string, reason: ?string} */
    private function result(string $nonce, string $result, ?string $reason): array
    {
        return ['nonce' => $nonce, 'result' => $result, 'reason' => $reason];
    }

    private function cut(mixed $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
