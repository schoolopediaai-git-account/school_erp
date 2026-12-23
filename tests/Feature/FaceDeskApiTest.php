<?php

use App\Jobs\SendPushMessages;
use App\Livewire\Attendance\FaceAttendanceQr;
use App\Models\AcademicSession;
use App\Models\Device;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffFaceDevice;
use App\Models\StaffFaceProfile;
use App\Models\StaffFaceScan;
use App\Models\StaffFaceTemplate;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\StaffAttendancePushService;
use App\Services\StaffFace\FaceDeskService;
use App\Services\StaffFace\FaceMatcher;
use App\Services\StaffLocation\StaffLocationEventService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Push;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Face Desk, staff face attendance on the office computer
| (staff-face-desk-contract.md 3, 4, 5): the desk and its approval, every
| scan matched per Face ID with SFace cosine, only ACTIVE staff marked,
| registering faces with a Face ID, the status hook, and the desks page.
|
| Wednesday 9 September 2026. School 08:00-14:30, grace 10 minutes; face
| repeat 5 minutes, check-out after 30 minutes.
*/

/** A deterministic SFace-like print: 128 random numbers from a seed. */
function fdFace(int $seed): array
{
    mt_srand($seed);
    $v = [];
    for ($i = 0; $i < FaceMatcher::DIMS; $i++) {
        $v[] = mt_rand(-1000, 1000) / 1000;
    }
    mt_srand();

    return $v;
}

/** The same face with some noise (0 = identical; 0.3 is still well over 0.9 cosine). */
function fdLike(array $face, float $noise, int $seed = 99): array
{
    $other = fdFace($seed);

    return array_map(fn ($a, $b) => $a + $noise * $b, $face, $other);
}

/** Halfway between two faces: $t 0 = $a, 1 = $b. */
function fdMix(array $a, array $b, float $t): array
{
    return array_map(fn ($x, $y) => (1 - $t) * $x + $t * $y, $a, $b);
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 07:30'));
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $clerk = Role::where('code', 'clerk')->value('id');
    $this->taker = User::factory()->create(['role_id' => $clerk, 'name' => 'Gate Taker']);
    $this->office = User::factory()->create(['role_id' => $clerk, 'name' => 'Office Head']);
    $this->outsider = User::factory()->create(['role_id' => $clerk]);
    foreach (['attendance.staff.face', 'attendance.face.enrol'] as $ability) {
        UserAbility::create(['user_id' => $this->taker->id, 'ability' => $ability, 'granted' => true]);
    }
    UserAbility::create(['user_id' => $this->office->id, 'ability' => 'attendance.face.qr', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    $this->anita = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Anita', 'last_name' => 'Sharma', 'status' => 'ACTIVE']);
    $this->bharat = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Bharat', 'last_name' => 'Singh', 'status' => 'ACTIVE']);
    $this->chetan = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Chetan', 'last_name' => 'Joshi', 'status' => 'ACTIVE']);

    // Anita FID-0001 and Bharat FID-0002, three prints each.
    $this->faces = [$this->anita->id => fdFace(1), $this->bharat->id => fdFace(2)];
    $number = 0;
    foreach ($this->faces as $staffId => $face) {
        $profile = StaffFaceProfile::query()->create([
            'staff_id' => $staffId, 'face_id' => StaffFaceProfile::faceIdFor(++$number), 'version' => 1,
            'model_version' => FaceMatcher::MODEL_VERSION, 'registered_at' => now(),
        ]);
        foreach ([0.0, 0.05, 0.1] as $i => $noise) {
            StaffFaceTemplate::query()->create([
                'staff_id' => $staffId, 'face_profile_id' => $profile->id,
                'embedding' => StaffFaceTemplate::pack(fdLike($face, $noise, 50 + $i)), 'dims' => FaceMatcher::DIMS,
                'model_version' => FaceMatcher::MODEL_VERSION, 'enrolled_at' => now(),
            ]);
        }
    }

    $this->settings = StaffLocationSetting::current();
    $this->settings->update(['is_enabled' => true, 'method' => StaffLocationSetting::METHOD_FACE]);

    $this->deskKey = (string) Str::uuid();
    $this->photo = 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0".str_repeat('x', 200));

    // The desk app's calls: its token (all the login's abilities, as the login gives) and header.
    $this->api = function (?User $user = null, ?array $abilities = null) {
        $user ??= $this->taker;
        Sanctum::actingAs($user, $abilities ?? ['attendance.staff.face', 'attendance.face.enrol']);

        return $this->withHeader('X-Face-Desk', $this->deskKey);
    };

    $this->register = fn (?User $user = null) => ($this->api)($user)->postJson('/api/v1/face-desk/device', [
        'desk_key' => $this->deskKey, 'name' => 'OFFICE-PC', 'app_version' => '1.0.0',
    ]);

    $this->approved = function () {
        ($this->register)()->assertOk();
        $desk = StaffFaceDevice::query()->desks()->sole();
        app(FaceDeskService::class)->approve($desk, $this->office->id);

        return $desk->fresh();
    };

    $this->scan = fn (array $face, array $extra = []) => ($this->api)()->postJson('/api/v1/face-desk/scan', array_merge([
        'embedding' => $face,
        'model_version' => FaceMatcher::MODEL_VERSION,
        'photo' => $this->photo,
        'live_check' => true,
        'blinks' => 2,
        'spoof_score' => 0.93,
        'nonce' => (string) Str::uuid(),
    ], $extra));

    $this->enrol = fn (Staff $staff, array $face, array $extra = []) => ($this->api)()->postJson('/api/v1/face-desk/enrol', array_merge([
        'staff_id' => $staff->id,
        'embeddings' => [fdLike($face, 0.05, 71), fdLike($face, 0.2, 72), fdLike($face, 0.2, 73)],
        'model_version' => FaceMatcher::MODEL_VERSION,
        'photo' => $this->photo,
        'live_check' => true,
        'consent' => true,
    ], $extra));

    $this->at = fn (string $time) => $this->travelTo(Carbon::parse("2026-09-09 {$time}"));
    $this->day = fn (Staff $staff) => StaffAttendance::query()->where('staff_id', $staff->id)->where('date', '2026-09-09')->first();
});

// ------------------------------------------------------------------ the desk

it('matches real SFace prints from the Face Desk app the way the app sends them', function () {
    // Raw FaceRecognizerSF.feature() output from Face Desk's own models
    // (tests/Fixtures/sface-prints.json): three photos of one face to
    // register, two more photos of it (brighter, blurred) and another person.
    $prints = json_decode((string) file_get_contents(base_path('tests/Fixtures/sface-prints.json')), true);
    ($this->approved)();

    ($this->api)()->postJson('/api/v1/face-desk/enrol', [
        'staff_id' => $this->chetan->id,
        'embeddings' => $prints['enrol'],
        'model_version' => FaceMatcher::MODEL_VERSION,
        'photo' => $this->photo,
        'live_check' => true,
        'consent' => true,
    ])->assertOk()->assertJsonPath('face_id', 'FID-0003');

    ($this->scan)($prints['scan_same'])->assertOk()
        ->assertJsonPath('result', 'accepted')
        ->assertJsonPath('staff.face_id', 'FID-0003')
        ->assertJsonPath('staff.id', $this->chetan->id);

    ($this->at)('08:10');
    ($this->scan)($prints['scan_same_blurred'])->assertOk()
        ->assertJsonPath('staff.face_id', 'FID-0003');

    ($this->scan)($prints['stranger'])->assertOk()
        ->assertJsonPath('result', 'refused')
        ->assertJsonPath('staff', null);
});

it('refuses a login token without Face attendance: staff, with code forbidden', function () {
    ($this->api)($this->outsider, ['dashboard.view'])->postJson('/api/v1/face-desk/device', [
        'desk_key' => $this->deskKey, 'name' => 'OFFICE-PC',
    ])->assertStatus(403)->assertJson(['code' => 'forbidden', 'message' => 'This login cannot take face attendance.']);

    // The login has the tick but the token was made without it.
    ($this->api)($this->taker, ['dashboard.view'])->getJson('/api/v1/face-desk/device')->assertStatus(403)->assertJsonPath('code', 'forbidden');

    expect(StaffFaceDevice::query()->count())->toBe(0);
});

it('registers a desk as pending and answers the settings', function () {
    ($this->register)()
        ->assertOk()
        ->assertJsonPath('desk.name', 'OFFICE-PC')
        ->assertJsonPath('desk.status', 'pending')
        ->assertJsonPath('desk.approved_by', null)
        ->assertJsonPath('settings.model_version', 'opencv-sface-1')
        ->assertJsonPath('settings.dims', 128)
        ->assertJsonPath('settings.live_check', true)
        ->assertJsonPath('settings.blinks', 2)
        ->assertJsonPath('settings.school', 'Test School')
        ->assertJsonPath('settings.school_logo_url', null)
        ->assertJsonPath('can_enrol', true);

    $desk = StaffFaceDevice::query()->sole();
    expect($desk->kind)->toBe('desktop')->and($desk->desk_key)->toBe($this->deskKey)
        ->and($desk->user_id)->toBe($this->taker->id)->and($desk->app_version)->toBe('1.0.0')
        ->and($desk->valid_on)->toBeNull();

    // Again: the same row, refreshed.
    ($this->register)()->assertOk();
    expect(StaffFaceDevice::query()->count())->toBe(1);

    // The key in the body must be the header's.
    ($this->api)()->postJson('/api/v1/face-desk/device', ['desk_key' => (string) Str::uuid(), 'name' => 'X'])->assertStatus(422);
    // No header at all.
    Sanctum::actingAs($this->taker, ['attendance.staff.face']);
    $this->withHeaders(['X-Face-Desk' => ''])->getJson('/api/v1/face-desk/device')->assertStatus(422);
});

it('refuses scans on a pending desk with desk_pending, and takes them once approved', function () {
    ($this->register)()->assertOk();

    ($this->scan)($this->faces[$this->anita->id])->assertStatus(403)->assertJsonPath('code', 'desk_pending');
    ($this->api)()->getJson('/api/v1/face-desk/today')->assertStatus(403)->assertJsonPath('code', 'desk_pending');
    expect(StaffFaceScan::query()->count())->toBe(0);

    app(FaceDeskService::class)->approve(StaffFaceDevice::query()->sole(), $this->office->id);
    ($this->api)()->getJson('/api/v1/face-desk/device')
        ->assertOk()
        ->assertJsonPath('desk.status', 'approved')
        ->assertJsonPath('desk.approved_by', 'Office Head')
        ->assertJsonPath('desk.approved_at', '09/09/2026 07:30');

    ($this->at)('07:52');
    ($this->scan)(fdLike($this->faces[$this->anita->id], 0.08, 7))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('result', 'accepted')
        ->assertJsonPath('kind', 'in')
        ->assertJsonPath('time', '07:52')
        ->assertJsonPath('staff.id', $this->anita->id)
        ->assertJsonPath('staff.name', 'Anita Sharma')
        ->assertJsonPath('staff.face_id', 'FID-0001')
        ->assertJsonPath('status_label', 'Present')
        ->assertJsonPath('badges.early_in', true)
        ->assertJsonPath('message', 'Check-in 07:52 · Early in');

    $scan = StaffFaceScan::query()->sole();
    $day = ($this->day)($this->anita);
    expect($day->source)->toBe(StaffAttendance::SOURCE_FACE)->and($day->checkIn())->toBe('07:52')
        ->and($scan->face_profile_id)->toBe(StaffFaceProfile::query()->where('face_id', 'FID-0001')->value('id'))
        ->and((float) $scan->spoof_score)->toBe(0.93)
        ->and($scan->blinks)->toBe(2)
        ->and($scan->device_id)->toBe(StaffFaceDevice::query()->sole()->id)
        ->and((float) $scan->score)->toBeGreaterThan(0.9)
        ->and($scan->photo_path)->toStartWith('face/scans/2026-09-09/');
});

it('refuses a stopped desk with desk_stopped, and asks again as pending', function () {
    $desk = ($this->approved)();
    app(FaceDeskService::class)->stop($desk, $this->office->id);

    ($this->scan)($this->faces[$this->anita->id])->assertStatus(403)->assertJsonPath('code', 'desk_stopped');
    ($this->api)()->getJson('/api/v1/face-desk/device')->assertOk()->assertJsonPath('desk.status', 'stopped');

    // Request again.
    ($this->register)()->assertOk()->assertJsonPath('desk.status', 'pending');
    ($this->scan)($this->faces[$this->anita->id])->assertStatus(403)->assertJsonPath('code', 'desk_pending');
});

it('keeps a desk to the login that registered it', function () {
    ($this->approved)();
    UserAbility::create(['user_id' => $this->outsider->id, 'ability' => 'attendance.staff.face', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    // Another login on the same computer has no desk of its own yet.
    ($this->api)($this->outsider, ['attendance.staff.face'])->postJson('/api/v1/face-desk/scan', [
        'embedding' => $this->faces[$this->anita->id], 'model_version' => FaceMatcher::MODEL_VERSION, 'nonce' => (string) Str::uuid(),
    ])->assertStatus(403)->assertJsonPath('code', 'desk_stopped');
});

it('answers 423 face_off while face attendance is switched off', function () {
    ($this->approved)();
    $this->settings->update(['method' => StaffLocationSetting::METHOD_LOCATION]);

    ($this->scan)($this->faces[$this->anita->id])->assertStatus(423)->assertJsonPath('code', 'face_off');
    // The device answer still works, so the app can show its state.
    ($this->api)()->getJson('/api/v1/face-desk/device')->assertOk();
});

// ------------------------------------------------------------------ scans

it('with Both, takes a scan from the phone app only inside the school area', function () {
    // School point in Jaipur, 100 m allowed.
    $this->school->update(['latitude' => 26.9124000, 'longitude' => 75.7873000]);
    $this->settings->update(['method' => StaffLocationSetting::METHOD_BOTH, 'allowed_distance_m' => 100]);
    app(SchoolContext::class)->forget();
    ($this->approved)();

    $phone = fn (array $extra) => ($this->api)()->withHeader('User-Agent', 'FaceAttendanceAndroid/1.0.2')
        ->postJson('/api/v1/face-desk/scan', array_merge([
            'embedding' => fdLike($this->faces[$this->anita->id], 0.08, 7),
            'model_version' => FaceMatcher::MODEL_VERSION, 'photo' => $this->photo,
            'live_check' => true, 'blinks' => 2, 'spoof_score' => 0.93, 'nonce' => (string) Str::uuid(),
        ], $extra));

    // The device answer tells the phone what to check.
    ($this->api)()->getJson('/api/v1/face-desk/device')
        ->assertJsonPath('settings.location_check', true)
        ->assertJsonPath('settings.method', 'both')
        ->assertJsonPath('settings.school_latitude', 26.9124)
        ->assertJsonPath('settings.school_longitude', 75.7873)
        ->assertJsonPath('settings.allowed_distance_m', 100);

    ($this->at)('07:52');
    // No location (an old app), then about 1.1 km away, then a weak reading.
    $phone([])->assertOk()->assertJsonPath('result', 'refused')
        ->assertJsonPath('reason', 'This phone did not send its location. Turn on location, or update the Face Attendance app.');
    $phone(['latitude' => 26.9224, 'longitude' => 75.7873, 'accuracy_m' => 12])->assertOk()
        ->assertJsonPath('result', 'refused')
        ->assertJsonPath('reason', 'You are outside the school area (1112 m away). Face attendance works only within 100 m of the school.');
    $phone(['latitude' => 26.9124, 'longitude' => 75.7873, 'accuracy_m' => 250])->assertOk()
        ->assertJsonPath('result', 'refused');
    expect(($this->day)($this->anita))->toBeNull();

    // Inside: marked.
    $phone(['latitude' => 26.9126, 'longitude' => 75.7874, 'accuracy_m' => 15])->assertOk()
        ->assertJsonPath('result', 'accepted')
        ->assertJsonPath('staff.id', $this->anita->id);
    expect(($this->day)($this->anita))->not->toBeNull();
});

it('with Both, never asks the office computer for a location, and never checks with By face', function () {
    $this->school->update(['latitude' => 26.9124000, 'longitude' => 75.7873000]);
    $this->settings->update(['method' => StaffLocationSetting::METHOD_BOTH]);
    app(SchoolContext::class)->forget();
    ($this->approved)();

    ($this->at)('07:52');
    ($this->scan)(fdLike($this->faces[$this->anita->id], 0.08, 7))->assertOk()->assertJsonPath('result', 'accepted');

    // By face only: the phone is not checked and is told so.
    $this->settings->update(['method' => StaffLocationSetting::METHOD_FACE]);
    ($this->api)()->getJson('/api/v1/face-desk/device')->assertJsonPath('settings.location_check', false);
    ($this->at)('07:53');
    ($this->api)()->withHeader('User-Agent', 'FaceAttendanceAndroid/1.0.2')->postJson('/api/v1/face-desk/scan', [
        'embedding' => fdLike($this->faces[$this->bharat->id], 0.08, 8),
        'model_version' => FaceMatcher::MODEL_VERSION, 'photo' => $this->photo,
        'live_check' => true, 'blinks' => 2, 'spoof_score' => 0.93, 'nonce' => (string) Str::uuid(),
    ])->assertOk()->assertJsonPath('result', 'accepted');
});

it('refuses a stranger and keeps no staff on the scan', function () {
    ($this->approved)();

    ($this->scan)(fdFace(77))
        ->assertOk()
        ->assertJsonPath('result', 'refused')
        ->assertJsonPath('reason', 'Not recognised. Try again, or ask the office to mark the register.')
        ->assertJsonPath('staff', null);

    $scan = StaffFaceScan::query()->sole();
    expect($scan->staff_id)->toBeNull()->and($scan->face_profile_id)->toBeNull()
        ->and(StaffAttendance::query()->count())->toBe(0);
});

it('refuses a face that looks like two Face IDs (the margin)', function () {
    ($this->approved)();

    ($this->scan)(fdMix($this->faces[$this->anita->id], $this->faces[$this->bharat->id], 0.5))
        ->assertJsonPath('result', 'refused')
        ->assertJsonPath('reason', fn (string $r) => str_starts_with($r, 'Not sure who this is'))
        ->assertJsonPath('staff', null);

    $scan = StaffFaceScan::query()->sole();
    expect($scan->staff_id)->toBeIn([$this->anita->id, $this->bharat->id])
        ->and($scan->face_profile_id)->not->toBeNull()
        ->and(StaffAttendance::query()->count())->toBe(0);
});

it('refuses a face close to only one of a Face ID’s photos (the support)', function () {
    ($this->approved)();
    $shown = fdFace(901);
    $profile = StaffFaceProfile::query()->create([
        'staff_id' => $this->chetan->id, 'face_id' => 'FID-0003', 'model_version' => FaceMatcher::MODEL_VERSION, 'registered_at' => now(),
    ]);
    foreach ([$shown, fdFace(902), fdFace(903)] as $print) {
        StaffFaceTemplate::query()->create([
            'staff_id' => $this->chetan->id, 'face_profile_id' => $profile->id, 'embedding' => StaffFaceTemplate::pack($print),
            'dims' => FaceMatcher::DIMS, 'model_version' => FaceMatcher::MODEL_VERSION, 'enrolled_at' => now(),
        ]);
    }

    ($this->scan)(fdLike($shown, 0.01, 83))->assertJsonPath('result', 'refused')->assertJsonPath('staff', null);
    expect(($this->day)($this->chetan))->toBeNull();
});

it('refuses a scan without the live check, of the wrong model, or of the wrong size', function () {
    ($this->approved)();

    ($this->scan)($this->faces[$this->anita->id], ['live_check' => false])
        ->assertJsonPath('result', 'refused')
        ->assertJsonPath('reason', fn (string $r) => str_starts_with($r, 'Live person check failed'));
    ($this->scan)($this->faces[$this->anita->id], ['model_version' => 'human-faceres-1'])
        ->assertJsonPath('result', 'refused')->assertJsonPath('reason', 'This app is out of date. Update Face Desk.');
    ($this->scan)(array_slice($this->faces[$this->anita->id], 0, 100))
        ->assertJsonPath('result', 'refused')->assertJsonPath('reason', 'This app is out of date. Update Face Desk.');

    expect(StaffFaceScan::query()->where('result', 'refused')->count())->toBe(3);

    // Bad input: a 422 with the first problem as the message.
    ($this->scan)($this->faces[$this->anita->id], ['nonce' => ''])->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['nonce']]);

    // The switch off: no live check needed.
    $this->settings->update(['face_live_check' => false]);
    ($this->scan)($this->faces[$this->anita->id], ['live_check' => false])->assertJsonPath('result', 'accepted');
});

it('never matches the old kiosk’s prints', function () {
    ($this->approved)();
    StaffFaceTemplate::query()->update(['model_version' => FaceMatcher::OLD_MODEL_VERSION]);

    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('result', 'refused')->assertJsonPath('staff', null);
});

it('refuses ON_LEAVE and resigned staff as not active, keeping who it was for the office', function (string $status) {
    ($this->approved)();
    $profileId = StaffFaceProfile::query()->where('staff_id', $this->anita->id)->value('id');
    // Set straight in the table: ON_LEAVE keeps the face anyway, and a resigned
    // face is retired at once by the status hook (tested below).
    Staff::query()->whereKey($this->anita->id)->update(['status' => $status]);

    ($this->scan)($this->faces[$this->anita->id])
        ->assertOk()
        ->assertJsonPath('result', 'refused')
        ->assertJsonPath('reason', 'Not active: attendance not marked.')
        ->assertJsonPath('staff', null);

    $scan = StaffFaceScan::query()->sole();
    expect($scan->staff_id)->toBe($this->anita->id)->and($scan->face_profile_id)->toBe($profileId)
        ->and(StaffAttendance::query()->count())->toBe(0);
})->with(['ON_LEAVE', 'RESIGNED']);

it('ignores a repeat scan and takes an out after the gap', function () {
    ($this->approved)();
    ($this->at)('08:20');
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('kind', 'in')->assertJsonPath('status_label', 'Late');

    ($this->at)('08:22');
    ($this->scan)($this->faces[$this->anita->id])
        ->assertJsonPath('result', 'ignored')
        ->assertJsonPath('reason', 'Already marked at 08:20.')
        ->assertJsonPath('staff.face_id', 'FID-0001');

    ($this->at)('16:10');
    ($this->scan)($this->faces[$this->anita->id])
        ->assertJsonPath('kind', 'out')
        ->assertJsonPath('message', 'Check-out 16:10 · Late out');

    $day = ($this->day)($this->anita);
    expect($day->checkIn())->toBe('08:20')->and($day->checkOut())->toBe('16:10');
});

it('only logs a scan on a day marked by hand, and ignores a closed day', function () {
    ($this->approved)();
    StaffAttendance::query()->create([
        'school_id' => $this->school->id, 'staff_id' => $this->anita->id, 'date' => '2026-09-09',
        'status' => 'P', 'source' => StaffAttendance::SOURCE_MANUAL,
    ]);
    ($this->scan)($this->faces[$this->anita->id])
        ->assertJsonPath('result', 'ignored')
        ->assertJsonPath('reason', 'The day was marked by the school, so this is only logged.');

    Holiday::query()->create(['school_id' => $this->school->id, 'date' => '2026-09-09', 'name' => 'Founders Day', 'applies_to' => Holiday::APPLIES_STAFF]);
    ($this->scan)($this->faces[$this->bharat->id])
        ->assertJsonPath('result', 'ignored')
        ->assertJsonPath('reason', 'Holiday: Founders Day');
    expect(($this->day)($this->bharat))->toBeNull();
});

it('gives a repeated nonce the same answer and saves it once', function () {
    ($this->approved)();
    $nonce = (string) Str::uuid();

    $first = ($this->scan)($this->faces[$this->anita->id], ['nonce' => $nonce])->assertJsonPath('result', 'accepted')->json();
    ($this->at)('09:00');
    $again = ($this->scan)($this->faces[$this->anita->id], ['nonce' => $nonce])->json();

    expect($again)->toBe($first)->and(StaffFaceScan::query()->count())->toBe(1);
});

it('pushes the staff member on an accepted scan', function () {
    $key = storage_path('framework/testing-face-desk-push-key.json');
    file_put_contents($key, json_encode(['project_id' => 'desk-test']));
    config(['push.enabled' => true, 'push.project_id' => 'desk-test', 'firebase.projects.app.credentials' => $key]);
    Push::forget();
    Bus::fake();

    $anitaLogin = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->anita->update(['user_id' => $anitaLogin->id]);
    Device::create(['user_id' => $anitaLogin->id, 'token' => 'desk-'.$anitaLogin->id, 'platform' => 'android']);
    app(RoleAbilities::class)->forget();

    ($this->approved)();
    ($this->at)('08:02');
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('result', 'accepted');

    app(Push::class)->flush();
    $sent = collect(Bus::dispatchedSync(SendPushMessages::class))->flatMap(fn ($job) => $job->messages)->values();
    expect($sent->firstWhere('user_id', $anitaLogin->id)['body'] ?? null)->toBe('In at 08:02');

    @unlink($key);
    Push::forget();
});

it('sends one In push a day, whether location or the face marked it first', function () {
    $key = storage_path('framework/testing-face-desk-push-key.json');
    file_put_contents($key, json_encode(['project_id' => 'desk-test']));
    config(['push.enabled' => true, 'push.project_id' => 'desk-test', 'firebase.projects.app.credentials' => $key]);
    Push::forget();
    Bus::fake();

    $anitaLogin = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->anita->update(['user_id' => $anitaLogin->id]);
    Device::create(['user_id' => $anitaLogin->id, 'token' => 'desk-'.$anitaLogin->id, 'platform' => 'android']);
    app(RoleAbilities::class)->forget();

    // The phone's location marks her in first (Both), then the face scan.
    ($this->at)('07:55');
    app(StaffAttendancePushService::class)->marked($this->anita->fresh(), 'in', now(), true);
    ($this->approved)();
    ($this->at)('08:02');
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('result', 'accepted')->assertJsonPath('kind', 'in');

    // Out by face after the gap: one Out push; a second Out pushes nothing.
    ($this->at)('14:40');
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('kind', 'out');
    ($this->at)('15:20');
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('kind', 'out');

    app(Push::class)->flush();
    $bodies = collect(Bus::dispatchedSync(SendPushMessages::class))->flatMap(fn ($job) => $job->messages)
        ->where('user_id', $anitaLogin->id)->pluck('body')->values()->all();
    expect($bodies)->toBe(['In at 07:55', 'Out at 14:40']);

    @unlink($key);
    Push::forget();
});

it('tells the desk whether a face is registered, without saving', function () {
    ($this->approved)();
    $check = fn (array $face) => ($this->api)()->postJson('/api/v1/face-desk/check', ['embedding' => $face, 'model_version' => FaceMatcher::MODEL_VERSION]);

    $check(fdLike($this->faces[$this->anita->id], 0.1))->assertOk()->assertExactJson(['ok' => true, 'registered' => true]);
    $check(fdFace(777))->assertOk()->assertExactJson(['ok' => true, 'registered' => false]);
    $check([1, 2, 3])->assertStatus(422)->assertJsonPath('message', 'This app is out of date. Update Face Desk.');

    expect(StaffFaceScan::query()->count())->toBe(0);
});

it('counts in, out and not yet in for today, with Face IDs', function () {
    ($this->approved)();
    ($this->at)('07:50');
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('kind', 'in');
    ($this->scan)($this->faces[$this->bharat->id])->assertJsonPath('kind', 'in');
    ($this->at)('14:40');
    ($this->scan)($this->faces[$this->bharat->id])->assertJsonPath('kind', 'out');

    ($this->api)()->getJson('/api/v1/face-desk/today')
        ->assertOk()
        ->assertJsonPath('counts', ['in' => 1, 'out' => 1, 'not_in' => 1])
        ->assertJsonPath('lists.in.0.name', 'Anita Sharma')
        ->assertJsonPath('lists.in.0.face_id', 'FID-0001')
        ->assertJsonPath('lists.in.0.time', '07:50')
        ->assertJsonPath('lists.out.0.face_id', 'FID-0002')
        ->assertJsonPath('lists.not_in.0.name', 'Chetan Joshi')
        ->assertJsonPath('lists.not_in.0.face_id', null);
});

it('closes face days still in at school end, and a later out replaces it', function () {
    ($this->approved)();
    ($this->at)('07:55');
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('kind', 'in');

    ($this->at)('15:05');
    expect(app(StaffLocationEventService::class)->autoCheckOut())->toBe(1);
    expect(($this->day)($this->anita)->checkOut())->toBe('14:30');

    ($this->at)('16:00');
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('kind', 'out');
    expect(($this->day)($this->anita)->check_out_auto)->toBeFalse();
});

// ------------------------------------------------------------------ faces

it('lists only ACTIVE staff, with the Face ID of a live SFace face', function () {
    ($this->approved)();
    Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Deepa', 'status' => 'RESIGNED']);
    Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Esha', 'status' => 'ON_LEAVE']);

    $rows = collect(($this->api)()->getJson('/api/v1/face-desk/staff')->assertOk()->json('data'));

    expect($rows->pluck('id')->sort()->values()->all())->toBe(collect([$this->anita->id, $this->bharat->id, $this->chetan->id])->sort()->values()->all());
    $anita = $rows->firstWhere('id', $this->anita->id);
    expect($anita['face_id'])->toBe('FID-0001')->and($anita['face_registered'])->toBeTrue()
        ->and($anita['registered_on'])->toBe('09/09/2026')->and($anita['version'])->toBe(1)
        ->and($anita)->toHaveKeys(['name', 'designation', 'department', 'employee_code']);
    expect($rows->firstWhere('id', $this->chetan->id)['face_registered'])->toBeFalse();

    // Old kiosk prints count as not registered.
    StaffFaceTemplate::query()->where('staff_id', $this->bharat->id)->update(['model_version' => FaceMatcher::OLD_MODEL_VERSION]);
    $rows = collect(($this->api)()->getJson('/api/v1/face-desk/staff')->json('data'));
    expect($rows->firstWhere('id', $this->bharat->id)['face_registered'])->toBeFalse();
});

it('keeps Register faces to the enrol permission', function () {
    ($this->approved)();

    ($this->api)($this->taker, ['attendance.staff.face'])->getJson('/api/v1/face-desk/staff')
        ->assertStatus(403)->assertJsonPath('code', 'forbidden');
});

it('registers a face with the next Face ID, and keeps it with version 2 when redone', function () {
    ($this->approved)();
    $face = fdFace(3);
    StaffFaceTemplate::query()->create([
        'staff_id' => $this->chetan->id, 'embedding' => StaffFaceTemplate::pack(fdFace(30)), 'dims' => 1024,
        'model_version' => FaceMatcher::OLD_MODEL_VERSION, 'enrolled_at' => now(),
    ]);

    ($this->enrol)($this->chetan, $face)
        ->assertOk()
        ->assertExactJson(['ok' => true, 'message' => 'Face registered for Chetan Joshi (FID-0003).', 'face_id' => 'FID-0003', 'version' => 1]);

    // The old kiosk print went; three SFace prints on the Face ID.
    $profile = StaffFaceProfile::query()->where('staff_id', $this->chetan->id)->sole();
    expect(StaffFaceTemplate::query()->where('staff_id', $this->chetan->id)->count())->toBe(3)
        ->and(StaffFaceTemplate::query()->where('staff_id', $this->chetan->id)->where('face_profile_id', $profile->id)->count())->toBe(3)
        ->and($profile->registered_by)->toBe($this->taker->id);

    ($this->enrol)($this->chetan, fdLike($face, 0.1, 5))
        ->assertOk()
        ->assertJsonPath('face_id', 'FID-0003')
        ->assertJsonPath('version', 2);
    expect(StaffFaceTemplate::query()->where('staff_id', $this->chetan->id)->count())->toBe(3)
        ->and(StaffFaceProfile::query()->count())->toBe(3);

    // Chetan is matched now.
    ($this->scan)(fdLike($face, 0.05, 9))->assertJsonPath('result', 'accepted')->assertJsonPath('staff.face_id', 'FID-0003');
});

it('refuses to register a face already registered as another Face ID, naming it', function () {
    ($this->approved)();

    ($this->enrol)($this->chetan, $this->faces[$this->anita->id])
        ->assertStatus(422)
        ->assertJsonPath('message', 'This face is already registered as FID-0001, Anita Sharma.');

    expect(StaffFaceProfile::query()->where('staff_id', $this->chetan->id)->exists())->toBeFalse();
});

it('refuses prints that are not one person, and a staff member who is not active', function () {
    ($this->approved)();

    ($this->enrol)($this->chetan, fdFace(3), ['embeddings' => [fdFace(3), fdFace(4), fdFace(5)]])
        ->assertStatus(422)->assertJsonPath('message', 'The photos do not look like the same person. Take them again.');

    $this->chetan->update(['status' => 'RESIGNED']);
    ($this->enrol)($this->chetan, fdFace(3))
        ->assertStatus(422)
        ->assertJsonPath('message', 'This staff member is not active (Resigned). Faces can be registered only for active staff.');

    ($this->enrol)($this->bharat, fdFace(3), ['consent' => false])->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['consent']]);
    expect(StaffFaceProfile::query()->where('staff_id', $this->chetan->id)->exists())->toBeFalse();
});

it('removes a face and retires the Face ID, which comes back with the next version', function () {
    ($this->approved)();

    ($this->api)()->deleteJson('/api/v1/face-desk/enrol/'.$this->anita->id)
        ->assertOk()->assertExactJson(['ok' => true, 'message' => 'Face removed for Anita Sharma (FID-0001).']);

    $profile = StaffFaceProfile::query()->where('staff_id', $this->anita->id)->sole();
    expect($profile->retired_at)->not->toBeNull()
        ->and(StaffFaceTemplate::query()->where('staff_id', $this->anita->id)->count())->toBe(0);
    ($this->scan)($this->faces[$this->anita->id])->assertJsonPath('result', 'refused');

    ($this->enrol)($this->anita, $this->faces[$this->anita->id])->assertOk()->assertJsonPath('face_id', 'FID-0001')->assertJsonPath('version', 2);
    expect($profile->fresh()->retired_at)->toBeNull();
});

it('retires the Face ID at once when a staff member leaves, and keeps it on leave', function () {
    $this->bharat->update(['status' => 'ON_LEAVE']);
    expect(StaffFaceProfile::query()->where('staff_id', $this->bharat->id)->value('retired_at'))->toBeNull()
        ->and(StaffFaceTemplate::query()->where('staff_id', $this->bharat->id)->count())->toBe(3);

    $this->anita->update(['status' => 'RESIGNED']);
    expect(StaffFaceProfile::query()->where('staff_id', $this->anita->id)->value('retired_at'))->not->toBeNull()
        ->and(StaffFaceTemplate::query()->where('staff_id', $this->anita->id)->count())->toBe(0);
});

it('never gives a Face ID number twice, even after one is retired', function () {
    ($this->approved)();
    StaffFaceProfile::query()->where('staff_id', $this->bharat->id)->update(['retired_at' => now()]);
    StaffFaceTemplate::query()->where('staff_id', $this->bharat->id)->delete();

    ($this->enrol)($this->chetan, fdFace(3))->assertOk()->assertJsonPath('face_id', 'FID-0003');
});

// ------------------------------------------------------------------ the desks page

it('opens Face attendance desks only with its tick, on the page and on every click', function () {
    $this->actingAs($this->outsider)->get('/attendance/face-qr')->assertForbidden();
    Livewire::actingAs($this->outsider)->test(FaceAttendanceQr::class)->assertForbidden();

    $this->actingAs($this->office)->get('/attendance/face-qr')
        ->assertOk()
        ->assertSee('Face attendance desks')
        ->assertSee('Install Face Desk on the office computer, sign in, then approve it here.');
});

it('approves and stops a desk from the page, Stop after the confirm box', function () {
    ($this->register)()->assertOk();
    $desk = StaffFaceDevice::query()->sole();

    $page = Livewire::actingAs($this->office)->test(FaceAttendanceQr::class)
        ->assertSee('OFFICE-PC')
        ->assertSee('Gate Taker')
        ->assertSee('Waiting for approval')
        ->assertSee('1.0.0')
        ->call('approve', $desk->id)
        ->assertSee('Approved');

    expect($desk->fresh()->approved_by)->toBe($this->office->id);

    $page->call('askStop', $desk->id)
        ->assertSee('Stop this computer?')
        ->call('cancelStop')
        ->assertDontSee('Stop this computer?');
    expect($desk->fresh()->stopped_at)->toBeNull();

    $page->call('askStop', $desk->id)->call('stop')->assertSee('Stopped');
    expect($desk->fresh()->stopped_by)->toBe($this->office->id);
    ($this->scan)($this->faces[$this->anita->id])->assertStatus(403)->assertJsonPath('code', 'desk_stopped');
});

it('lists the ACTIVE staff still to register, and an empty state with no desk', function () {
    Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Deepa', 'last_name' => 'Rao', 'status' => 'RESIGNED']);

    Livewire::actingAs($this->office)->test(FaceAttendanceQr::class)
        ->assertSee('No computer yet')
        ->assertSee('Staff still to register with Face Desk')
        ->assertSee('Chetan Joshi')
        ->assertDontSee('Deepa Rao')
        ->assertDontSeeHtml('data-reg="'.$this->anita->id.'"')
        ->assertViewHas('toRegister', fn ($list) => $list->pluck('id')->all() === [$this->chetan->id]);
});
