<?php

namespace App\Services\StaffFace;

use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffFaceDevice;
use App\Models\StaffFaceProfile;
use App\Models\StaffFaceScan;
use App\Models\StaffFaceTemplate;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\StaffAttendancePushService;
use App\Services\StaffLocation\StaffDayStatus;
use App\Services\StaffOrderService;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Context\SchoolContext;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The core of staff face attendance, shared by Face Desk (FaceDeskService,
 * staff-face-desk-contract.md) and the daily jobs: saving a scan and
 * rebuilding the day, the answer card, today's counts, removing a face, the
 * auto check-out and the daily prune. The phone browser kiosk that started
 * here is switched off (staff-face-desktop-plan.md 4a).
 *
 * Who takes the attendance comes only from the desk's login; who is marked
 * comes only from the face match, never from the app. Every scan is
 * logged (staff_face_scans), accepted or not. After an accepted scan **the
 * day is rebuilt from the day's accepted face scans**: check-in = the first,
 * check-out = the last out. A day marked by hand (manual, import, biometric)
 * is never changed - the scan is only logged. A day the staff app made from
 * the phone's location is taken over by the face (Both: the face decides).
 */
class FaceKioskService
{
    /** A scan photo bigger than this (bytes) is not kept. */
    public const MAX_PHOTO_BYTES = 200_000;

    public function __construct(
        protected readonly SchoolContext $context,
        protected readonly AttendanceService $attendance,
        protected readonly FaceQrService $qr,
        protected readonly FaceMatcher $matcher,
    ) {}

    // ------------------------------------------------------------ shared

    /** Stop a desk (or an old kiosk phone) now. */
    public function stop(StaffFaceDevice $d, int $byUserId): void
    {
        if ($d->stopped_at !== null) {
            return;
        }

        $d->update(['stopped_at' => Carbon::now(), 'stopped_by' => $byUserId]);
    }

    /** Why today is closed for staff (Sunday, holiday, out of session), or null. */
    public function closedReason(): ?string
    {
        return $this->attendance->closedReason(Carbon::today(), Holiday::APPLIES_STAFF);
    }

    /**
     * Today's counts and names (staff-face-desk-contract.md 4.5); each entry
     * carries the staff member's live Face ID.
     *
     * @return array{counts: array{in: int, out: int, not_in: int}, lists: array{in: list<array<string, mixed>>, out: list<array<string, mixed>>, not_in: list<array<string, mixed>>}}
     */
    public function today(?User $viewer = null): array
    {
        $empty = ['counts' => ['in' => 0, 'out' => 0, 'not_in' => 0], 'lists' => ['in' => [], 'out' => [], 'not_in' => []]];
        $today = Carbon::today();

        if ($this->closedReason() !== null) {
            return $empty;
        }

        $settings = StaffLocationSetting::current();
        $staff = $this->onRollStaff();
        $days = StaffAttendance::query()
            ->where('date', $today->toDateString())
            ->whereIn('staff_id', $staff->modelKeys())
            ->get()
            ->keyBy('staff_id');
        $leave = app(LeaveService::class)->onLeaveOn($today);
        $faceIds = $this->liveFaceIds();

        $lists = $empty['lists'];
        foreach ($staff as $member) {
            /** @var StaffAttendance|null $day */
            $day = $days->get($member->id);
            $person = [
                'staff_id' => $member->id,
                'name' => $member->fullName(),
                'designation' => $member->lookupLabel('designation_code'),
                'face_id' => $faceIds[$member->id] ?? null,
            ];

            if ($day !== null && $day->check_out !== null) {
                $lists['out'][] = $person + ['time' => $day->checkOut(), 'badges' => $settings->timeBadges($day)];
            } elseif ($day !== null && $day->check_in !== null) {
                $lists['in'][] = $person + ['time' => $day->checkIn(), 'badges' => $settings->timeBadges($day)];
            } elseif ($day === null || $day->status === Status::ABSENT) {
                $onLeave = (isset($leave[$member->id]) && ! $leave[$member->id]->half_day) || $member->status === 'ON_LEAVE';
                if (! $onLeave) {
                    $lists['not_in'][] = $person + ['time' => null, 'badges' => null];
                }
            }
        }

        // Newest first for in and out: the person just scanned is on top.
        usort($lists['in'], fn ($a, $b) => strcmp((string) $b['time'], (string) $a['time']));
        usort($lists['out'], fn ($a, $b) => strcmp((string) $b['time'], (string) $a['time']));

        return [
            'counts' => ['in' => count($lists['in']), 'out' => count($lists['out']), 'not_in' => count($lists['not_in'])],
            'lists' => $lists,
        ];
    }

    /**
     * Delete a staff member's registered face and retire their Face ID
     * (Remove, or the staff member left). The profile row stays, so the
     * Face ID comes back with the next version if they are registered again.
     */
    public function removeFace(int $staffId): void
    {
        $paths = DB::transaction(function () use ($staffId) {
            $paths = StaffFaceTemplate::query()->where('staff_id', $staffId)->whereNotNull('photo_path')->pluck('photo_path')->all();
            StaffFaceTemplate::query()->where('staff_id', $staffId)->delete();
            StaffFaceProfile::query()->where('staff_id', $staffId)->whereNull('retired_at')->update(['retired_at' => Carbon::now()]);

            return $paths;
        });

        $this->deleteFiles($paths);
        $this->matcher->forget();
    }

    // ------------------------------------------------------------ daily

    /**
     * Close the face days still "in" at the school end time
     * (StaffLocationEventService::autoCheckOut() does the same for location
     * days): check_out = school end, check_out_auto = 1. A real face out
     * later replaces it.
     */
    public function autoCheckOut(?CarbonInterface $now = null): int
    {
        $now = Carbon::instance($now ?? now());
        $settings = StaffLocationSetting::current();
        $todayDone = $now->greaterThanOrEqualTo($settings->timeOn($now, $settings->school_end_time)->addMinutes(30));

        $days = StaffAttendance::query()
            ->where('source', StaffAttendance::SOURCE_FACE)
            ->whereNotNull('check_in')
            ->whereNull('check_out')
            ->where('date', $todayDone ? '<=' : '<', $now->toDateString())
            ->get();

        $closed = 0;
        foreach ($days as $day) {
            DB::transaction(function () use ($day, $settings, &$closed) {
                $locked = StaffAttendance::query()->whereKey($day->id)->lockForUpdate()->first();

                if ($locked === null || $locked->source !== StaffAttendance::SOURCE_FACE || $locked->check_out !== null) {
                    return;
                }

                $end = substr($settings->school_end_time, 0, 8);
                $in = (string) $locked->check_in;

                $locked->update([
                    'check_out' => $in > $end ? $in : $end,
                    'check_out_auto' => true,
                    'check_out_sent_late' => false,
                ]);
                $closed++;
            });
        }

        return $closed;
    }

    /**
     * The daily face task: delete scan photos older than
     * keep_face_photos_days (the log rows stay), the face prints of staff
     * who left, and old QR codes.
     *
     * @return array{photos: int, faces: int, codes: int}
     */
    public function prune(?CarbonInterface $now = null): array
    {
        $settings = StaffLocationSetting::current();
        $before = Carbon::instance($now ?? now())->startOfDay()->subDays(max(1, (int) $settings->keep_face_photos_days));

        $photos = 0;
        StaffFaceScan::query()
            ->where('scanned_at', '<', $before)
            ->whereNotNull('photo_path')
            ->select(['id', 'photo_path'])
            ->chunkById(500, function ($scans) use (&$photos) {
                $this->deleteFiles($scans->pluck('photo_path')->all());
                StaffFaceScan::query()->whereIn('id', $scans->modelKeys())->update(['photo_path' => null]);
                $photos += $scans->count();
            });

        // Face prints and live Face IDs of staff not on the roll any more
        // (left, or removed).
        $leftIds = StaffFaceTemplate::query()
            ->whereDoesntHave('staff', fn ($q) => $q->whereIn('status', FaceMatcher::ON_ROLL))
            ->distinct()
            ->pluck('staff_id')
            ->merge(StaffFaceProfile::query()->whereNull('retired_at')
                ->whereDoesntHave('staff', fn ($q) => $q->whereIn('status', FaceMatcher::ON_ROLL))
                ->pluck('staff_id'))
            ->unique()
            ->values();

        // ON_LEAVE keeps the face: the staff member comes back.
        foreach ($leftIds as $staffId) {
            $this->removeFace((int) $staffId);
        }

        return ['photos' => $photos, 'faces' => $leftIds->count(), 'codes' => $this->qr->prune()];
    }

    // ------------------------------------------------------------ inside

    /**
     * Save an accepted scan and rebuild the day, under a lock on the staff
     * member so two desks at the same moment never make two rows.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function accept(User $u, Staff $staff, StaffLocationSetting $settings, array $row, Carbon $date, ?LeaveRequest $leave): array
    {
        Staff::query()->whereKey($staff->id)->lockForUpdate()->first();

        $day = StaffAttendance::query()
            ->where('staff_id', $staff->id)
            ->where('date', $date->toDateString())
            ->lockForUpdate()
            ->first();

        if ($day !== null && ! in_array($day->source, [StaffAttendance::SOURCE_FACE, StaffAttendance::SOURCE_LOCATION], true)) {
            return $this->log($row + ['staff_attendance_id' => $day->id], StaffFaceScan::RESULT_IGNORED, __('The day was marked by the school, so this is only logged.'), $staff, $day);
        }

        $accepted = StaffFaceScan::query()
            ->where('staff_id', $staff->id)
            ->where('result', StaffFaceScan::RESULT_ACCEPTED)
            ->whereBetween('scanned_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->orderBy('scanned_at')->orderBy('id')
            ->get(['id', 'kind', 'scanned_at']);

        /** @var Carbon $now */
        $now = $row['scanned_at'];
        $last = $accepted->last();
        $firstIn = $accepted->firstWhere('kind', StaffFaceScan::KIND_IN);

        if ($last !== null && $last->scanned_at->copy()->addMinutes((int) $settings->face_repeat_minutes)->greaterThan($now)) {
            return $this->log($row + ['staff_attendance_id' => $day?->id], StaffFaceScan::RESULT_IGNORED, __('Already marked at :time.', ['time' => $last->scanned_at->format('H:i')]), $staff, $day);
        }

        if ($firstIn !== null && $firstIn->scanned_at->copy()->addMinutes((int) $settings->face_out_gap_minutes)->greaterThan($now)) {
            return $this->log($row + ['staff_attendance_id' => $day?->id], StaffFaceScan::RESULT_IGNORED, __('Already marked at :time.', ['time' => $last->scanned_at->format('H:i')]), $staff, $day);
        }

        $kind = $firstIn === null ? StaffFaceScan::KIND_IN : StaffFaceScan::KIND_OUT;
        $scan = StaffFaceScan::query()->create($row + [
            'kind' => $kind,
            'result' => StaffFaceScan::RESULT_ACCEPTED,
            'reason' => null,
            'staff_attendance_id' => $day?->id,
        ]);

        $day = $this->rebuild($u, $staff, $settings, $date, $day, $leave);
        $scan->forceFill(['staff_attendance_id' => $day->id])->save();

        // The staff member's own push, and the principal's on the first in
        // (owner, 2026-12-15); sent once the answer has gone.
        app(StaffAttendancePushService::class)->marked($staff, $kind === StaffFaceScan::KIND_IN ? 'in' : 'out', $now, $kind === StaffFaceScan::KIND_IN);

        return $this->answer($scan, $staff, $day);
    }

    /** The day from its accepted face scans: first in, last out (last wins). */
    protected function rebuild(User $u, Staff $staff, StaffLocationSetting $settings, Carbon $date, ?StaffAttendance $day, ?LeaveRequest $leave): StaffAttendance
    {
        $range = [$date->copy()->startOfDay(), $date->copy()->endOfDay()];

        $scans = StaffFaceScan::query()
            ->where('staff_id', $staff->id)
            ->where('result', StaffFaceScan::RESULT_ACCEPTED)
            ->whereBetween('scanned_at', $range)
            ->orderBy('scanned_at')->orderBy('id')
            ->get();

        /** @var StaffFaceScan $firstIn */
        $firstIn = $scans->firstWhere('kind', StaffFaceScan::KIND_IN);
        $lastOut = $scans->where('kind', StaffFaceScan::KIND_OUT)->last();

        $status = $leave?->half_day
            ? Status::HALF_DAY
            : StaffDayStatus::afterCheckOut(StaffDayStatus::forCheckIn($firstIn->scanned_at, $settings), $lastOut?->scanned_at, $settings);

        // Closed by the auto check-out with no face out since: it stands.
        $keepAuto = $lastOut === null && $day?->source === StaffAttendance::SOURCE_FACE && $day->check_out_auto && $day->check_out !== null;

        $values = [
            'status' => $status,
            'check_in' => $firstIn->scanned_at->format('H:i:s'),
            'check_out' => $keepAuto ? $day->check_out : $lastOut?->scanned_at->format('H:i:s'),
            'check_out_auto' => $keepAuto,
            'check_in_sent_late' => false,
            'check_out_sent_late' => false,
            'source' => StaffAttendance::SOURCE_FACE,
            'marked_by' => $u->id,
        ];

        if ($day === null) {
            $day = StaffAttendance::query()->create($values + [
                'school_id' => $staff->school_id,
                'academic_session_id' => $this->context->sessionId(),
                'staff_id' => $staff->id,
                'date' => $date->toDateString(),
            ]);
        } else {
            $day->update($values);
        }

        // Every scan of the day points at it, those made before it too.
        StaffFaceScan::query()
            ->where('staff_id', $staff->id)
            ->whereBetween('scanned_at', $range)
            ->whereNull('staff_attendance_id')
            ->update(['staff_attendance_id' => $day->id]);

        return $day;
    }

    /**
     * Save a scan that changed nothing (ignored or refused) and answer it.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function log(array $row, string $result, string $reason, ?Staff $staff, ?StaffAttendance $day = null): array
    {
        if (! array_key_exists('staff_attendance_id', $row) && $staff !== null) {
            $row['staff_attendance_id'] = StaffAttendance::query()->where('staff_id', $staff->id)->where('date', Carbon::today()->toDateString())->value('id');
        }

        $scan = StaffFaceScan::query()->create($row + [
            'result' => $result,
            'reason' => mb_substr($reason, 0, 200),
            'kind' => null,
        ]);

        return $this->answer($scan, $staff, $day);
    }

    /**
     * The answer card for a saved scan (staff-face-desk-contract.md 4.3),
     * with the Face ID the scan matched. The staff member is shown when the
     * face was matched surely; never on a refused scan.
     *
     * @return array<string, mixed>
     */
    protected function answer(StaffFaceScan $scan, ?Staff $staff, ?StaffAttendance $day = null): array
    {
        $accepted = $scan->result === StaffFaceScan::RESULT_ACCEPTED;
        $settings = StaffLocationSetting::current();
        $badges = $accepted && $day ? $settings->timeBadges($day) : ['early_in' => false, 'early_out' => false, 'late_out' => false];
        $time = $scan->scanned_at->format('H:i');

        $message = $scan->reason ?? '';
        if ($accepted) {
            $parts = [$scan->kind === StaffFaceScan::KIND_IN ? __('Check-in :time', ['time' => $time]) : __('Check-out :time', ['time' => $time])];
            if ($scan->kind === StaffFaceScan::KIND_IN && $badges['early_in']) {
                $parts[] = __('Early in');
            }
            if ($scan->kind === StaffFaceScan::KIND_OUT && $badges['early_out']) {
                $parts[] = __('Early out');
            }
            if ($scan->kind === StaffFaceScan::KIND_OUT && $badges['late_out']) {
                $parts[] = __('Late out');
            }
            $message = implode(' · ', $parts);
        }

        $shown = $scan->result === StaffFaceScan::RESULT_REFUSED ? null : $staff;

        return [
            'ok' => true,
            'result' => $scan->result,
            'reason' => $scan->reason,
            'kind' => $scan->kind,
            'time' => $time,
            'staff' => $shown === null ? null : [
                'id' => $shown->id,
                'name' => $shown->fullName(),
                'designation' => $shown->lookupLabel('designation_code'),
                'face_id' => $scan->face_profile_id !== null
                    ? StaffFaceProfile::query()->whereKey($scan->face_profile_id)->value('face_id')
                    : null,
            ],
            'status_label' => $accepted && $day ? Status::label($day->status) : null,
            'badges' => $badges,
            'message' => $message,
        ];
    }

    /**
     * The answer saved for a nonce already seen, so a retry gets the same
     * card. Another login's nonce is refused, never echoed back.
     *
     * @return array<string, mixed>|null
     */
    protected function earlier(string $nonce, User $u): ?array
    {
        if ($nonce === '') {
            return null;
        }

        // scope-exempt: the nonce is unique across schools, so the lookup must be too.
        $found = StaffFaceScan::withoutGlobalScopes()->where('nonce', $nonce)->first();
        if ($found === null) {
            return null;
        }

        if ((int) $found->user_id !== (int) $u->id) {
            return [
                'ok' => true, 'result' => StaffFaceScan::RESULT_REFUSED, 'reason' => __('This scan id (nonce) was already used.'),
                'kind' => null, 'time' => Carbon::now()->format('H:i'), 'staff' => null, 'status_label' => null,
                'badges' => ['early_in' => false, 'early_out' => false, 'late_out' => false],
                'message' => __('This scan id (nonce) was already used.'),
            ];
        }

        $staff = $found->staff_id ? Staff::query()->with('photo')->find($found->staff_id) : null;
        $day = $found->staff_attendance_id ? StaffAttendance::query()->find($found->staff_attendance_id) : null;

        return $this->answer($found, $staff, $day);
    }

    /**
     * Live Face IDs, by staff id.
     *
     * @return array<int, string>
     */
    protected function liveFaceIds(): array
    {
        return StaffFaceProfile::query()->whereNull('retired_at')->pluck('face_id', 'staff_id')->all();
    }

    /**
     * On-roll staff of the school in the staff order (department ->
     * designation -> name).
     *
     * @return Collection<int, Staff>
     */
    protected function onRollStaff(): Collection
    {
        $query = Staff::query()->whereIn('status', FaceMatcher::ON_ROLL)->with('photo');

        return app(StaffOrderService::class)->applyTo($query)
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get();
    }

    /** Save a "data:image/jpeg;base64,..." photo on the private disk; null when it is not a small JPEG. */
    protected function savePhoto(mixed $photo, string $folder): ?string
    {
        if (! is_string($photo) || $photo === '') {
            return null;
        }

        $data = preg_replace('#^data:image/jpe?g;base64,#', '', $photo);
        $bytes = base64_decode((string) $data, true);

        if ($bytes === false || strlen($bytes) > self::MAX_PHOTO_BYTES || ! str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return null;
        }

        $path = $folder.'/'.Str::uuid()->toString().'.jpg';
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }

    /** @param  list<string|null>  $paths */
    protected function deleteFiles(array $paths): void
    {
        $paths = array_values(array_filter($paths));
        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }
    }

    protected static function cut(?string $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
