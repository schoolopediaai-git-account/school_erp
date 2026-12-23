<?php

namespace App\Services\StaffFace;

use App\Exceptions\DomainRefusal;
use App\Models\Holiday;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffFaceDevice;
use App\Models\StaffFaceProfile;
use App\Models\StaffFaceScan;
use App\Models\StaffFaceTemplate;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Services\LeaveService;
use App\Services\StaffLocation\SchoolGeo;
use App\Support\Access\Abilities;
use App\Support\Auth\SignInScreen;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Face Desk, the staff face attendance app on the office computer
 * (staff-face-desk-contract.md 4, staff-face-desktop-plan.md 4a).
 *
 *  - A desk is a staff_face_devices row of kind desktop, owned by the login
 *    that registered it and known by its desk key. It is pending until
 *    someone with Face attendance desks approves it; Stop ends it until it
 *    asks again. The approval stands in for the phone's location check.
 *  - Every scan is matched per Face ID (FaceMatcher); the app never sends a
 *    staff id. Only ACTIVE staff are marked: any other status is refused
 *    "not active", with the staff member and Face ID kept on the scan for
 *    the office.
 *  - Faces are registered here only, and only for ACTIVE staff. Registering
 *    makes or reuses the staff member's Face ID (FID-0001 ...): the same ID
 *    with the next version when registered again.
 *
 * Saving an accepted scan, rebuilding the day and the answer card are the
 * shared core's (FaceKioskService).
 */
class FaceDeskService extends FaceKioskService
{
    /** DomainRefusal kinds the controller turns into HTTP statuses (contract 3). */
    public const KIND_FORBIDDEN = 'forbidden';

    public const KIND_PENDING = 'desk_pending';

    public const KIND_STOPPED = 'desk_stopped';

    public const KIND_FACE_OFF = 'face_off';

    public const ABILITY = 'attendance.staff.face';

    public const ENROL_ABILITY = 'attendance.face.enrol';

    /** Exactly three prints at registration: straight after a blink, a little left, a little right. */
    public const ENROL_PRINTS = 3;

    /** Blinks the app asks for before a scan (contract 4.1 settings). */
    public const BLINKS = 2;

    /**
     * The User-Agent the Face Attendance phone app sends. With Both, a scan
     * from the phone counts only inside the school area (owner, 2026-12-16);
     * the office computer's Face Desk has no location and is not checked.
     */
    public const PHONE_AGENT = 'FaceAttendanceAndroid/';

    // ------------------------------------------------------------ the desk

    /**
     * POST device (contract 4.1): make this login's desk (pending), or
     * refresh its name, app version, IP and last seen. A stopped desk asks
     * again and is pending once more.
     */
    public function register(User $u, string $deskKey, string $name, ?string $appVersion, ?string $ip, ?string $ua): StaffFaceDevice
    {
        $this->allowed($u);

        $now = Carbon::now();
        $values = [
            'name' => mb_substr($name, 0, 100),
            'app_version' => self::cut($appVersion, 20),
            'ip_address' => self::cut($ip, 45),
            'user_agent' => self::cut($ua, 255),
            'last_seen_at' => $now,
        ];

        try {
            return $this->saveDesk($u, $deskKey, $values, $now);
        } catch (QueryException $e) {
            // The same desk made a moment ago by a parallel call: refresh that one.
            if ($this->findDesk($u, $deskKey) === null) {
                throw $e;
            }

            return $this->saveDesk($u, $deskKey, $values, $now);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function saveDesk(User $u, string $deskKey, array $values, Carbon $now): StaffFaceDevice
    {
        return DB::transaction(function () use ($u, $deskKey, $values, $now) {
            $desk = $this->findDesk($u, $deskKey, lock: true);

            if ($desk === null) {
                return StaffFaceDevice::query()->create($values + [
                    'user_id' => $u->id,
                    'kind' => StaffFaceDevice::KIND_DESKTOP,
                    'desk_key' => $deskKey,
                    'linked_at' => $now,
                ]);
            }

            if ($desk->stopped_at !== null) {
                // "Request again": pending until approved once more.
                $values += ['stopped_at' => null, 'stopped_by' => null, 'approved_at' => null, 'approved_by' => null, 'linked_at' => $now];
            }

            $desk->update($values);

            return $desk;
        });
    }

    /**
     * GET device (contract 4.2): this login's desk, with only last_seen_at
     * changed. A desk never registered is told to ask (desk_stopped, whose
     * screen has Request again).
     */
    public function current(User $u, string $deskKey): StaffFaceDevice
    {
        $this->allowed($u);

        $desk = $this->findDesk($u, $deskKey);
        if ($desk === null) {
            throw new DomainRefusal(__('This computer is not set up as a Face Desk yet. Press Request again.'), null, self::KIND_STOPPED);
        }

        $desk->forceFill(['last_seen_at' => Carbon::now()])->save();

        return $desk;
    }

    /**
     * The approved desk of this login, or the refusal that stops the call
     * (contract 3): no permission, not approved yet, stopped.
     */
    public function guardDesk(User $u, string $deskKey, bool $enrol = false): StaffFaceDevice
    {
        $this->allowed($u, $enrol);

        $desk = $this->findDesk($u, $deskKey);

        if ($desk === null || $desk->stopped_at !== null) {
            throw new DomainRefusal(__('This Face Desk was stopped by the office. Press Request again to ask for approval.'), null, self::KIND_STOPPED);
        }

        if ($desk->approved_at === null) {
            throw new DomainRefusal(__('Waiting for approval. Ask the office to approve this computer on Face attendance desks.'), null, self::KIND_PENDING);
        }

        $desk->forceFill(['last_seen_at' => Carbon::now()])->save();

        return $desk;
    }

    /** 423 face_off while the school does not take attendance by face. */
    public function guardFaceOn(): StaffLocationSetting
    {
        $settings = StaffLocationSetting::current();
        if (! $settings->usesFace()) {
            throw new DomainRefusal(__('Face attendance is switched off in Staff attendance settings.'), null, self::KIND_FACE_OFF);
        }

        return $settings;
    }

    /**
     * The device answer (contract 4.1, 4.2).
     *
     * @return array{desk: array<string, mixed>, settings: array<string, mixed>, can_enrol: bool}
     */
    public function deskAnswer(User $u, StaffFaceDevice $desk): array
    {
        $settings = StaffLocationSetting::current();
        $desk->loadMissing('approvedBy:id,name');
        $school = $this->context->school();

        return [
            'desk' => [
                'id' => $desk->id,
                'name' => $desk->name,
                'status' => $desk->deskStatus(),
                'approved_by' => $desk->approved_at !== null ? $desk->approvedBy?->name : null,
                'approved_at' => $desk->approved_at?->format('d/m/Y H:i'),
            ],
            'settings' => [
                'model_version' => FaceMatcher::MODEL_VERSION,
                'dims' => FaceMatcher::DIMS,
                'live_check' => (bool) $settings->face_live_check,
                'blinks' => self::BLINKS,
                'school' => $school instanceof School ? $school->name : (string) config('app.name'),
                // The school's logo for the app's header: the sign-in
                // screen's versioned public address, null with no logo.
                'school_logo_url' => app(SignInScreen::class)->school()['logo_url'],
                // With Both, the phone app checks it is inside the school
                // area before a scan (the server checks again on every scan).
                ...$this->locationCheck($settings, $school),
                // location / face / both: with Both the phone app will not
                // start until location is on; with By face it may be skipped.
                'method' => $settings->method,
            ],
            'can_enrol' => Abilities::allows($u, self::ENROL_ABILITY),
        ];
    }

    /** Whether the request comes from the Face Attendance phone app. */
    public static function isPhone(?string $ua): bool
    {
        return $ua !== null && str_starts_with($ua, self::PHONE_AGENT);
    }

    /**
     * What the phone app needs to check it is inside the school area: on
     * with Both and the school's point saved (Settings -> School details).
     *
     * @return array{location_check: bool, school_latitude: float|null, school_longitude: float|null, allowed_distance_m: int, max_accuracy_m: int}
     */
    public function locationCheck(StaffLocationSetting $settings, ?School $school): array
    {
        $on = $settings->is_enabled
            && $settings->method === StaffLocationSetting::METHOD_BOTH
            && $school instanceof School && SchoolGeo::hasPoint($school);

        return [
            'location_check' => $on,
            'school_latitude' => $on ? (float) $school->latitude : null,
            'school_longitude' => $on ? (float) $school->longitude : null,
            'allowed_distance_m' => (int) $settings->allowed_distance_m,
            'max_accuracy_m' => StaffLocationSetting::MAX_ACCURACY_M,
        ];
    }

    /**
     * Why a phone scan is outside the school area, or null when it may go
     * on (or no check applies).
     *
     * @param  array<string, mixed>  $data  latitude, longitude, accuracy_m from the phone
     */
    private function outsideSchool(StaffLocationSetting $settings, array $data): ?string
    {
        $school = $this->context->school();
        $check = $this->locationCheck($settings, $school instanceof School ? $school : null);

        if (! $check['location_check']) {
            return null;
        }

        if (! isset($data['latitude'], $data['longitude'])) {
            return __('This phone did not send its location. Turn on location, or update the Face Attendance app.');
        }

        $accuracy = isset($data['accuracy_m']) ? (float) $data['accuracy_m'] : null;
        if ($accuracy !== null && $accuracy > StaffLocationSetting::MAX_ACCURACY_M) {
            return __('The phone’s location is not exact enough (:m m). Turn on high accuracy location and try again.', ['m' => (int) round($accuracy)]);
        }

        $distance = SchoolGeo::between($check['school_latitude'], $check['school_longitude'], (float) $data['latitude'], (float) $data['longitude']);
        if ($distance > $check['allowed_distance_m']) {
            return __('You are outside the school area (:d m away). Face attendance works only within :a m of the school.', ['d' => $distance, 'a' => $check['allowed_distance_m']]);
        }

        return null;
    }

    /** Approve a desk on Face attendance desks. */
    public function approve(StaffFaceDevice $desk, int $byUserId): void
    {
        if ($desk->kind !== StaffFaceDevice::KIND_DESKTOP) {
            throw new DomainRefusal(__('That is not a Face Desk.'));
        }

        $desk->update(['approved_at' => Carbon::now(), 'approved_by' => $byUserId, 'stopped_at' => null, 'stopped_by' => null]);
    }

    /**
     * Every desk, newest call first, with its login and approver.
     *
     * @return Collection<int, StaffFaceDevice>
     */
    public function desks(): Collection
    {
        return StaffFaceDevice::query()->desks()
            ->with(['user:id,name,email', 'approvedBy:id,name', 'stoppedBy:id,name'])
            ->orderByRaw('last_seen_at IS NULL')
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->get();
    }

    /** One desk of the school, or null. */
    public function desk(int $id): ?StaffFaceDevice
    {
        /** @var StaffFaceDevice|null $desk */
        $desk = StaffFaceDevice::query()->desks()->find($id);

        return $desk;
    }

    // ------------------------------------------------------------ one scan

    /**
     * One face in front of the desk (contract 4.3). Always answers with a
     * card; the desk and the permission are checked before (guardDesk).
     *
     * @param  array<string, mixed>  $data  embedding, model_version, photo, live_check, blinks, spoof_score, nonce
     * @return array<string, mixed>
     */
    public function scan(User $u, StaffFaceDevice $desk, array $data, ?string $ip, ?string $ua): array
    {
        $nonce = (string) ($data['nonce'] ?? '');
        if ($earlier = $this->earlier($nonce, $u)) {
            return $earlier;
        }

        $settings = StaffLocationSetting::current();
        $now = Carbon::now();

        $row = [
            'academic_session_id' => $this->context->sessionId(),
            'device_id' => $desk->id,
            'user_id' => $u->id,
            'live_check' => (bool) ($data['live_check'] ?? false),
            'blinks' => isset($data['blinks']) ? max(0, min(255, (int) $data['blinks'])) : null,
            'spoof_score' => isset($data['spoof_score']) ? round((float) $data['spoof_score'], 4) : null,
            'ip_address' => self::cut($ip, 45),
            'user_agent' => self::cut($ua, 255),
            'nonce' => $nonce,
            'scanned_at' => $now,
            'photo_path' => $this->savePhoto($data['photo'] ?? null, 'face/scans/'.$now->format('Y-m-d')),
        ];

        $desk->forceFill(['last_scan_at' => $now])->save();

        $notRecognised = __('Not recognised. Try again, or ask the office to mark the register.');
        $refused = fn (string $reason, array $extra = []) => $this->log($row + $extra, StaffFaceScan::RESULT_REFUSED, $reason, null);

        $embedding = is_array($data['embedding'] ?? null) ? $data['embedding'] : [];
        if (($data['model_version'] ?? null) !== FaceMatcher::MODEL_VERSION || count($embedding) !== FaceMatcher::DIMS) {
            return $refused(__('This app is out of date. Update Face Desk.'));
        }

        if ($settings->face_live_check && ! $row['live_check']) {
            return $refused(__('Live person check failed. Look at the camera and blink twice.'));
        }

        if (self::isPhone($ua) && ($outside = $this->outsideSchool($settings, $data)) !== null) {
            return $refused($outside);
        }

        $best = $this->matcher->best($embedding);
        $scores = $best === null ? [] : ['score' => $best['score'], 'second_score' => $best['second_score']];

        if ($best === null || ! $this->matcher->passesThreshold($best, $settings)) {
            return $refused($notRecognised, $scores);
        }

        $matched = $scores + ['staff_id' => $best['staff_id'], 'face_profile_id' => $best['profile_id']];

        if (! $this->matcher->passesMargin($best, $settings)) {
            // Kept against the closest Face ID for the office, never shown on
            // the card: the desk is not sure who this is.
            return $refused(__('Not sure who this is: the face looks like more than one staff member. Try again, or ask the office to mark the register.'), $matched);
        }

        if (! $this->matcher->passesSupport($best, $settings)) {
            return $refused($notRecognised, $matched);
        }

        /** @var Staff|null $staff */
        $staff = Staff::query()->find($best['staff_id']);
        if ($staff === null) {
            return $refused($notRecognised, $scores);
        }

        // Only ACTIVE staff are marked (owner, 2026-12-15); ON_LEAVE too is refused.
        if ($staff->status !== FaceMatcher::ACTIVE) {
            return $refused(__('Not active: attendance not marked.'), $matched);
        }

        $row += $matched;
        $today = $now->copy()->startOfDay();

        if ($closed = $this->attendance->markingRefusal($today, Holiday::APPLIES_STAFF)) {
            return $this->log($row, StaffFaceScan::RESULT_IGNORED, $closed, $staff);
        }

        $leave = app(LeaveService::class)->onLeaveOn($today)[$staff->id] ?? null;
        if ($leave !== null && ! $leave->half_day) {
            return $this->log($row, StaffFaceScan::RESULT_IGNORED, __('On approved leave today.'), $staff);
        }

        try {
            return DB::transaction(fn () => $this->accept($u, $staff, $settings, $row, $today, $leave));
        } catch (QueryException $e) {
            // The same nonce saved a moment ago by a parallel retry.
            if ($earlier = $this->earlier($nonce, $u)) {
                return $earlier;
            }

            throw $e;
        }
    }

    /**
     * POST check (contract 4.4): is this face registered at all? A little
     * under the match threshold (0.10 less, never under 0.30) is still a
     * yes, so a registered person in poor light is not told "not
     * registered"; the scan decides who it is. Yes or no only, nothing saved.
     *
     * @param  array<int|string, mixed>  $embedding
     */
    public function isRegistered(array $embedding): bool
    {
        $best = $this->matcher->best($embedding);

        return $best !== null
            && $best['score'] >= max(FaceMatcher::SAME_PERSON, FaceMatcher::threshold(StaffLocationSetting::current()) - 0.10);
    }

    // ------------------------------------------------------------ faces

    /**
     * GET staff (contract 4.6): ACTIVE staff in the staff order, with their
     * Face ID. face_registered only for a live Face ID with SFace prints.
     *
     * @return list<array{id: int, name: string, designation: ?string, department: ?string, employee_code: ?string, face_id: ?string, face_registered: bool, registered_on: ?string, version: ?int}>
     */
    public function staffList(): array
    {
        $profiles = $this->liveProfiles();

        return $this->activeStaff()->map(function (Staff $member) use ($profiles) {
            /** @var StaffFaceProfile|null $profile */
            $profile = $profiles->get($member->id);

            return [
                'id' => $member->id,
                'name' => $member->fullName(),
                'designation' => $member->lookupLabel('designation_code'),
                'department' => $member->lookupLabel('department_code'),
                'employee_code' => $member->employee_code,
                'face_id' => $profile?->face_id,
                'face_registered' => $profile !== null,
                'registered_on' => $profile?->registered_at->format('d/m/Y'),
                'version' => $profile?->version,
            ];
        })->values()->all();
    }

    /**
     * ACTIVE staff with no live SFace face yet, for Face attendance desks.
     *
     * @return Collection<int, Staff>
     */
    public function staffToRegister(): Collection
    {
        $registered = $this->liveProfiles()->keys()->all();

        return $this->activeStaff()->reject(fn (Staff $member) => in_array($member->id, $registered, true))->values();
    }

    /**
     * POST enrol (contract 4.7): register (or redo) a staff member's face
     * from the three prints. Refused, nothing saved: not ACTIVE, the prints
     * are not one person, or the face is already another live Face ID.
     *
     * @param  list<mixed>  $embeddings
     * @return array{ok: true, message: string, face_id: string, version: int}
     */
    public function enrol(User $u, int $staffId, array $embeddings, string $modelVersion, ?string $photo, bool $liveCheck): array
    {
        $settings = StaffLocationSetting::current();

        if ($modelVersion !== FaceMatcher::MODEL_VERSION) {
            throw new DomainRefusal(__('This app is out of date. Update Face Desk.'));
        }

        if ($settings->face_live_check && ! $liveCheck) {
            throw new DomainRefusal(__('Live person check failed. Look at the camera and blink twice.'));
        }

        /** @var Staff|null $staff */
        $staff = Staff::query()->find($staffId);
        if ($staff === null) {
            throw new DomainRefusal(__('That staff member is no longer there. Reload the list.'), 'staff_id');
        }

        if ($staff->status !== FaceMatcher::ACTIVE) {
            throw new DomainRefusal(__('This staff member is not active (:status). Faces can be registered only for active staff.', [
                'status' => $staff->statusLabel(),
            ]), 'staff_id');
        }

        $prints = [];
        foreach ($embeddings as $embedding) {
            if (! is_array($embedding) || count($embedding) !== FaceMatcher::DIMS) {
                throw new DomainRefusal(__('This app is out of date. Update Face Desk.'));
            }
            $prints[] = array_map('floatval', array_values($embedding));
        }

        if (count($prints) !== self::ENROL_PRINTS) {
            throw new DomainRefusal(__('Take the 3 photos of the face: straight, a little left and a little right.'));
        }

        foreach ($prints as $i => $a) {
            foreach (array_slice($prints, $i + 1) as $b) {
                if (FaceMatcher::similarity($a, $b) < FaceMatcher::SAME_PERSON) {
                    throw new DomainRefusal(__('The photos do not look like the same person. Take them again.'));
                }
            }
        }

        // Never a face already registered as another live Face ID.
        $this->matcher->forget();
        $threshold = FaceMatcher::threshold($settings);
        foreach ($prints as $print) {
            $best = $this->matcher->best($print, exceptStaffId: $staff->id);
            if ($best !== null && $best['score'] >= $threshold) {
                $other = StaffFaceProfile::query()->with('staff')->find($best['profile_id']);

                throw new DomainRefusal(__('This face is already registered as :fid, :name.', [
                    'fid' => $other?->face_id ?? '—',
                    'name' => $other?->staff?->fullName() ?? __('another staff member'),
                ]));
            }
        }

        $now = Carbon::now();
        $photoPath = $this->savePhoto($photo, 'face/templates/'.$staff->id);

        [$profile, $old] = DB::transaction(function () use ($staff, $prints, $photoPath, $u, $now) {
            Staff::query()->whereKey($staff->id)->lockForUpdate()->first();

            /** @var StaffFaceProfile|null $profile */
            $profile = StaffFaceProfile::query()->where('staff_id', $staff->id)->lockForUpdate()->first();
            $values = [
                'model_version' => FaceMatcher::MODEL_VERSION,
                'registered_by' => $u->id,
                'registered_at' => $now,
                'retired_at' => null,
            ];

            if ($profile === null) {
                $profile = StaffFaceProfile::query()->create($values + [
                    'staff_id' => $staff->id,
                    'face_id' => $this->nextFaceId((int) $staff->school_id),
                    'version' => 1,
                ]);
            } else {
                $profile->update($values + ['version' => $profile->version + 1]);
            }

            // The old prints of any model go: the Face ID has these three now.
            $old = StaffFaceTemplate::query()->where('staff_id', $staff->id)->whereNotNull('photo_path')->pluck('photo_path')->all();
            StaffFaceTemplate::query()->where('staff_id', $staff->id)->delete();

            foreach ($prints as $i => $print) {
                StaffFaceTemplate::query()->create([
                    'staff_id' => $staff->id,
                    'face_profile_id' => $profile->id,
                    'embedding' => StaffFaceTemplate::pack($print),
                    'dims' => count($print),
                    'model_version' => FaceMatcher::MODEL_VERSION,
                    'photo_path' => $i === 0 ? $photoPath : null,
                    'enrolled_by' => $u->id,
                    'enrolled_at' => $now,
                ]);
            }

            return [$profile, $old];
        });

        $this->deleteFiles($old);
        $this->matcher->forget();

        return [
            'ok' => true,
            'message' => __('Face registered for :name (:fid).', ['name' => $staff->fullName(), 'fid' => $profile->face_id]),
            'face_id' => $profile->face_id,
            'version' => $profile->version,
        ];
    }

    /**
     * DELETE enrol/{staff} (contract 4.8): delete the prints and retire the
     * Face ID.
     *
     * @return array{ok: true, message: string}
     */
    public function remove(int $staffId): array
    {
        /** @var Staff|null $staff */
        $staff = Staff::query()->find($staffId);
        if ($staff === null) {
            throw new DomainRefusal(__('That staff member is no longer there. Reload the list.'));
        }

        $faceId = StaffFaceProfile::query()->where('staff_id', $staff->id)->value('face_id');
        $this->removeFace($staff->id);

        return [
            'ok' => true,
            'message' => $faceId !== null
                ? __('Face removed for :name (:fid).', ['name' => $staff->fullName(), 'fid' => $faceId])
                : __('Face removed for :name.', ['name' => $staff->fullName()]),
        ];
    }

    /**
     * A staff member's status changed: off the roll (anything but ACTIVE
     * and ON_LEAVE) retires the Face ID and deletes the prints at once.
     */
    public function statusChanged(Staff $staff): void
    {
        if (in_array($staff->status, FaceMatcher::ON_ROLL, true)) {
            return;
        }

        $has = StaffFaceTemplate::query()->where('staff_id', $staff->id)->exists()
            || StaffFaceProfile::query()->where('staff_id', $staff->id)->whereNull('retired_at')->exists();

        if ($has) {
            $this->removeFace($staff->id);
        }
    }

    // ------------------------------------------------------------ inside

    /** Throws 403 forbidden without the permission (and the enrol one when asked). */
    private function allowed(User $u, bool $enrol = false): void
    {
        if (! Abilities::allows($u, self::ABILITY) || ! $u->tokenCan(self::ABILITY)) {
            throw new DomainRefusal(__('This login cannot take face attendance.'), null, self::KIND_FORBIDDEN);
        }

        if ($enrol && (! Abilities::allows($u, self::ENROL_ABILITY) || ! $u->tokenCan(self::ENROL_ABILITY))) {
            throw new DomainRefusal(__('You do not have permission to register staff faces.'), null, self::KIND_FORBIDDEN);
        }
    }

    private function findDesk(User $u, string $deskKey, bool $lock = false): ?StaffFaceDevice
    {
        /** @var StaffFaceDevice|null $desk */
        $desk = StaffFaceDevice::query()->desks()
            ->where('user_id', $u->id)
            ->where('desk_key', $deskKey)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();

        return $desk;
    }

    /** The next Face ID of the school, under a lock on the school row; never reused. */
    private function nextFaceId(int $schoolId): string
    {
        School::query()->whereKey($schoolId)->lockForUpdate()->first();

        // scope-exempt: the numbers run per school; the school id is given.
        $max = StaffFaceProfile::withoutGlobalScopes()->where('school_id', $schoolId)->pluck('face_id')
            ->map(fn (string $id) => StaffFaceProfile::numberOf($id))
            ->max();

        return StaffFaceProfile::faceIdFor(((int) $max) + 1);
    }

    /**
     * Live Face IDs with SFace prints, by staff id.
     *
     * @return Collection<int, StaffFaceProfile>
     */
    private function liveProfiles(): Collection
    {
        return StaffFaceProfile::query()
            ->whereNull('retired_at')
            ->whereHas('templates', fn ($q) => $q->where('model_version', FaceMatcher::MODEL_VERSION))
            ->get()
            ->keyBy('staff_id');
    }

    /**
     * ACTIVE staff in the school's staff order.
     *
     * @return Collection<int, Staff>
     */
    private function activeStaff(): Collection
    {
        return $this->onRollStaff()->filter(fn (Staff $member) => $member->status === FaceMatcher::ACTIVE)->values();
    }
}
