<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffFaceProfile;
use App\Models\StaffFaceQrCode;
use App\Models\StaffFaceScan;
use App\Models\StaffFaceTemplate;
use App\Models\StaffLocationEvent;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\StaffFace\FaceMatcher;
use App\Services\StaffLocation\StaffLocationEventService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Schedule\DailyTasks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| Staff face attendance around Face Desk (the desk itself is FaceDeskApiTest):
| the daily face task, the scan photos behind the log's tick, and the method
| switch's effect on the staff app's location events.
|
| Wednesday 9 September 2026, school point in Jaipur.
*/

const SFK_LAT = 26.9124336;
const SFK_LNG = 75.7872709;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 07:30'));
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->school->forceFill(['latitude' => SFK_LAT, 'longitude' => SFK_LNG])->save();
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->taker = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id'), 'name' => 'Gate Taker']);

    $this->anita = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Anita', 'last_name' => 'Sharma', 'status' => 'ACTIVE']);
    $this->bharat = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Bharat', 'last_name' => 'Singh', 'status' => 'ACTIVE']);

    // A Face ID with three prints for each.
    foreach ([$this->anita, $this->bharat] as $i => $staff) {
        $profile = StaffFaceProfile::query()->create([
            'staff_id' => $staff->id, 'face_id' => StaffFaceProfile::faceIdFor($i + 1),
            'model_version' => FaceMatcher::MODEL_VERSION, 'registered_at' => now(),
        ]);
        foreach (range(1, 3) as $n) {
            StaffFaceTemplate::query()->create([
                'staff_id' => $staff->id, 'face_profile_id' => $profile->id,
                'embedding' => StaffFaceTemplate::pack(array_fill(0, FaceMatcher::DIMS, $n / 10)), 'dims' => FaceMatcher::DIMS,
                'model_version' => FaceMatcher::MODEL_VERSION, 'enrolled_at' => now(),
            ]);
        }
    }

    $this->settings = StaffLocationSetting::current();
    $this->settings->update(['is_enabled' => true, 'method' => StaffLocationSetting::METHOD_FACE]);

    $this->scanRow = function (array $extra = []) {
        return StaffFaceScan::query()->create($extra + [
            'user_id' => $this->taker->id, 'staff_id' => $this->anita->id, 'result' => 'accepted', 'kind' => 'in',
            'live_check' => true, 'nonce' => (string) Str::uuid(), 'scanned_at' => now(),
        ]);
    };
});

it('deletes old scan photos, and the faces and Face IDs of staff who left, in the daily task', function () {
    Storage::disk('local')->put('face/scans/2026-09-09/a.jpg', 'x');
    ($this->scanRow)(['photo_path' => 'face/scans/2026-09-09/a.jpg']);
    StaffFaceQrCode::query()->create(['code_hash' => hash('sha256', 'old'), 'valid_on' => '2026-09-08', 'expires_at' => '2026-09-08 10:00:00']);
    // Left without the status hook (set straight in the table): the task catches it.
    Staff::query()->whereKey($this->bharat->id)->update(['status' => 'RESIGNED']);

    $this->travelTo(Carbon::parse('2026-12-20 03:30'));
    app(DailyTasks::class)->find('attendance:face-prune')->run->__invoke(null);

    Storage::disk('local')->assertMissing('face/scans/2026-09-09/a.jpg');
    expect(StaffFaceScan::query()->value('photo_path'))->toBeNull()
        ->and(StaffFaceTemplate::query()->where('staff_id', $this->bharat->id)->count())->toBe(0)
        ->and(StaffFaceProfile::query()->where('staff_id', $this->bharat->id)->value('retired_at'))->not->toBeNull()
        ->and(StaffFaceTemplate::query()->where('staff_id', $this->anita->id)->count())->toBe(3)
        ->and(StaffFaceQrCode::query()->count())->toBe(0);
});

it('keeps the scan photos behind the log permission', function () {
    Storage::disk('local')->put('face/scans/2026-09-09/b.jpg', "\xFF\xD8\xFFx");
    $scan = ($this->scanRow)(['photo_path' => 'face/scans/2026-09-09/b.jpg']);

    $this->actingAs($this->taker)->get('/attendance/face-photo/'.$scan->id)->assertForbidden();

    UserAbility::create(['user_id' => $this->taker->id, 'ability' => 'reports.attendance.face-log', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->taker)->get('/attendance/face-photo/'.$scan->id)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
});

it('logs location events in Both mode without building a day', function () {
    $this->settings->update(['method' => StaffLocationSetting::METHOD_BOTH]);
    $user = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->anita->update(['user_id' => $user->id]);

    $result = app(StaffLocationEventService::class)->record($user->fresh(), [[
        'kind' => 'in', 'event_time' => now()->toIso8601String(), 'latitude' => SFK_LAT + 0.0001, 'longitude' => SFK_LNG,
        'accuracy_m' => 10, 'is_mock_location' => false, 'device_id' => 'p1', 'source' => 'geofence', 'nonce' => (string) Str::uuid(),
    ]], '203.0.113.7')[0];

    expect($result['result'])->toBe('accepted')
        ->and($result['reason'])->toBe('Face attendance decides the day; this is only logged.')
        ->and(StaffLocationEvent::query()->count())->toBe(1)
        ->and(StaffAttendance::query()->count())->toBe(0)
        ->and(app(StaffLocationEventService::class)->config($user)['enabled'])->toBeTrue();
});

it('refuses location events when the school takes attendance by face only', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->anita->update(['user_id' => $user->id]);

    $result = app(StaffLocationEventService::class)->record($user->fresh(), [[
        'kind' => 'in', 'event_time' => now()->toIso8601String(), 'latitude' => SFK_LAT + 0.0001, 'longitude' => SFK_LNG,
        'accuracy_m' => 10, 'is_mock_location' => false, 'device_id' => 'p1', 'source' => 'geofence', 'nonce' => (string) Str::uuid(),
    ]], '203.0.113.7')[0];

    expect($result['result'])->toBe('refused')
        ->and($result['reason'])->toBe('Attendance by location is switched off for the school.')
        ->and(StaffAttendance::query()->count())->toBe(0)
        ->and(app(StaffLocationEventService::class)->config($user)['enabled'])->toBeFalse();
});
