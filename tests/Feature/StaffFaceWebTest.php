<?php

use App\Livewire\Reports\StaffFaceReports;
use App\Livewire\Settings\LocationAttendanceSettings;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffFaceDevice;
use App\Models\StaffFaceLinkAttempt;
use App\Models\StaffFaceProfile;
use App\Models\StaffFaceScan;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Models\UserAbility;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Staff face attendance, the office web side (staff-face-kiosk-contract.md):
| Settings -> Staff attendance settings (method and face boxes), the
| register's Face badge and Reports -> Staff face attendance log behind its
| own tick. Face attendance desks is in FaceDeskApiTest.
|
| The clock is pinned to Wednesday 9 September 2026.
*/

const FACE_WEB_TEST_UA = 'Mozilla/5.0 (Linux; Android 14; SM-A145F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(Carbon::parse('2026-09-09 16:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->school->forceFill(['latitude' => 26.9124336, 'longitude' => 75.7872709])->save();
    app(SchoolContext::class)->forget();

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id'), 'name' => 'Kiran Clerk']);
    $this->taker = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id'), 'name' => 'Tara Taker']);

    $this->teacher = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'first_name' => 'Meena', 'last_name' => 'Rao']);

    $this->grant = function (User $user, string $ability) {
        UserAbility::create(['user_id' => $user->id, 'ability' => $ability, 'granted' => true]);
        app(RoleAbilities::class)->forget();
    };

    $this->faceOn = function (string $method = 'face') {
        StaffLocationSetting::current()->forceFill(['is_enabled' => true, 'method' => $method])->save();
    };

    $this->device = function (array $extra = []) {
        return StaffFaceDevice::create($extra + [
            'school_id' => $this->school->id,
            'user_id' => $this->taker->id,
            'valid_on' => '2026-09-09',
            'session_id' => Str::random(40),
            'linked_at' => '2026-09-09 07:30:00',
            'last_scan_at' => '2026-09-09 08:05:00',
            'ip_address' => '49.36.10.20',
            'user_agent' => FACE_WEB_TEST_UA,
        ]);
    };

    $this->scan = function (string $time, string $result, array $extra = []) {
        return StaffFaceScan::create($extra + [
            'school_id' => $this->school->id,
            'academic_session_id' => $this->session->id,
            'user_id' => $this->taker->id,
            'staff_id' => $this->teacher->id,
            'kind' => $result === 'accepted' ? 'in' : null,
            'result' => $result,
            'reason' => $result === 'refused' ? 'Not recognised. Try again, or ask the office to mark the register.' : null,
            'score' => $result === 'refused' ? 0.41 : 0.8234,
            'second_score' => 0.5512,
            'live_check' => true,
            'distance_m' => 25,
            'accuracy_m' => 12.5,
            'ip_address' => '49.36.10.20',
            'user_agent' => FACE_WEB_TEST_UA,
            'nonce' => (string) Str::uuid(),
            'scanned_at' => $time,
        ]);
    };
});

// ------------------------------------------------------------ settings

it('names the page Staff attendance settings and shows the location cards for By location', function () {
    Livewire::actingAs($this->user)->test(LocationAttendanceSettings::class)
        ->assertSee('Staff attendance settings')
        ->assertSee('How staff attendance is taken')
        ->assertSet('form.method', 'location')
        ->assertSee('Extra distance for out (metres)')
        ->assertSee('Keep location for (days)')
        ->assertDontSee('Match strictness')
        ->assertSee('The face scan is final. A day with no face scan stays unmarked.');
});

it('shows the face card for By face and Both, the school area and location cards only for Both', function () {
    $test = Livewire::actingAs($this->user)->test(LocationAttendanceSettings::class)
        ->set('form.method', 'face')
        ->assertSee('Match strictness')
        ->assertSee('Gap to the next person')
        ->assertSee('Second photo match')
        ->assertSee('Live person check')
        ->assertSee('Ignore a repeat scan within (minutes)')
        ->assertSee('Check-out only after (minutes)')
        ->assertSee('Keep scan photos (days)')
        // Face Desk runs on an approved office computer: no distance.
        ->assertDontSee('Allowed distance (range) in metres')
        ->assertDontSee('Extra distance for out (metres)')
        ->assertDontSee('Keep location for (days)');

    $test->set('form.method', 'both')
        ->assertSee('Match strictness')
        ->assertSee('Extra distance for out (metres)')
        ->assertSeeHtml('data-how="both"');
});

it('saves the method and the face boxes', function () {
    Livewire::actingAs($this->user)->test(LocationAttendanceSettings::class)
        ->set('form.is_enabled', true)
        ->set('form.method', 'both')
        ->set('form.face_desk_threshold', '0.55')
        ->set('form.face_desk_margin', '0.10')
        ->set('form.face_desk_support', '0.40')
        ->set('form.face_live_check', false)
        ->set('form.face_repeat_minutes', '10')
        ->set('form.face_out_gap_minutes', '60')
        ->set('form.keep_face_photos_days', '30')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        ->assertSet('form.method', 'both')
        ->assertSet('form.face_live_check', false);

    $s = StaffLocationSetting::current()->fresh();
    expect($s->method)->toBe('both')
        ->and((float) $s->face_desk_threshold)->toBe(0.55)
        ->and((float) $s->face_desk_margin)->toBe(0.1)
        ->and((float) $s->face_desk_support)->toBe(0.4)
        ->and((bool) $s->face_live_check)->toBeFalse()
        ->and((int) $s->face_repeat_minutes)->toBe(10)
        ->and((int) $s->face_out_gap_minutes)->toBe(60)
        ->and((int) $s->keep_face_photos_days)->toBe(30)
        ->and($s->usesFace())->toBeTrue()
        ->and($s->usesLocation())->toBeTrue()
        ->and($s->locationMarksDays())->toBeFalse();
});

it('refuses face boxes out of range and saves nothing', function (string $field, string $value) {
    Livewire::actingAs($this->user)->test(LocationAttendanceSettings::class)
        ->set('form.method', 'face')
        ->set('form.'.$field, $value)
        ->call('save')
        ->assertHasErrors(['form.'.$field]);

    expect(StaffLocationSetting::current()->fresh()->method)->toBe('location');
})->with([
    'strictness too high' => ['face_desk_threshold', '0.99'],
    'strictness too low' => ['face_desk_threshold', '0.10'],
    'gap too wide' => ['face_desk_margin', '0.5'],
    'second photo too low' => ['face_desk_support', '0.05'],
    'repeat zero' => ['face_repeat_minutes', '0'],
    'out gap too short' => ['face_out_gap_minutes', '2'],
    'photos too few days' => ['keep_face_photos_days', '3'],
    'unknown method' => ['method', 'gps'],
]);

// ------------------------------------------------------------ register badge

it('shows a Face badge, with its text, beside a day a face scan made', function () {
    $mark = StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->teacher->id, 'date' => '2026-09-09', 'status' => 'P',
        'check_in' => '07:52', 'source' => StaffAttendance::SOURCE_FACE,
    ]);

    $html = view('livewire.attendance.partials.location-badges', ['mark' => $mark])->render();

    expect($html)->toContain('data-badge="face"')
        ->and($html)->toContain('>Face<')
        ->and($html)->not->toContain('data-badge="location"');

    $mark->forceFill(['source' => StaffAttendance::SOURCE_LOCATION])->save();
    $html = view('livewire.attendance.partials.location-badges', ['mark' => $mark])->render();
    expect($html)->toContain('data-badge="location"')->and($html)->not->toContain('data-badge="face"');
});

// ------------------------------------------------------------ report

it('opens the face log only with its tick', function () {
    $this->actingAs($this->clerk)->get(route('reports.attendance.face'))->assertForbidden();
    Livewire::actingAs($this->clerk)->test(StaffFaceReports::class)->assertForbidden();

    ($this->grant)($this->clerk, 'reports.attendance.face-log');
    $this->actingAs($this->clerk)->get(route('reports.attendance.face'))
        ->assertOk()
        ->assertSee('Staff face attendance log');
});

it('lists the scans with result, score, taker, phone and distance, and filters them', function () {
    $profile = StaffFaceProfile::query()->create([
        'staff_id' => $this->teacher->id, 'face_id' => 'FID-0007', 'model_version' => 'opencv-sface-1', 'registered_at' => now(),
    ]);
    ($this->scan)('2026-09-09 07:52:00', 'accepted', ['face_profile_id' => $profile->id, 'spoof_score' => 0.9312]);
    ($this->scan)('2026-09-09 08:10:00', 'refused', ['staff_id' => null]);
    ($this->scan)('2026-09-09 08:20:00', 'ignored', ['reason' => 'Already marked at 07:52', 'user_id' => $this->clerk->id]);

    $test = Livewire::actingAs($this->user)->test(StaffFaceReports::class)
        ->assertSee('Meena Rao')
        ->assertSee('09/09/2026 07:52')
        ->assertSee('Check-in')
        ->assertSee('0.82')
        ->assertSee('next 0.55')
        ->assertSee('FID-0007')
        ->assertSee('real face 0.93')
        ->assertSee('Tara Taker')
        ->assertSee('Android 14 · Chrome')
        ->assertSee('25 m')
        ->assertSee('Not recognised')
        ->assertSee('Already marked at 07:52')
        ->assertViewHas('summary', fn (array $s) => $s === ['scans' => 3, 'accepted' => 1, 'ignored' => 1, 'refused' => 1]);

    $test->set('result', 'refused')
        ->assertViewHas('count', 1)
        ->assertDontSee('Already marked at 07:52');

    $test->set('result', '')->set('taker', $this->clerk->id)
        ->assertViewHas('count', 1)
        ->assertSee('Already marked at 07:52');

    // A result that is not one of the three is dropped.
    $test->set('taker', null)->set('result', 'maybe')->assertSet('result', '')->assertViewHas('count', 3);
});

it('opens a scan photo in a drawer', function () {
    $scan = ($this->scan)('2026-09-09 07:52:00', 'accepted', ['photo_path' => 'face/scans/2026-09-09/a.jpg']);
    $noPhoto = ($this->scan)('2026-09-09 08:52:00', 'accepted');

    Livewire::actingAs($this->user)->test(StaffFaceReports::class)
        ->assertSeeHtml('dusk="photo-'.$scan->id.'"')
        ->assertDontSeeHtml('dusk="photo-'.$noPhoto->id.'"')
        ->call('openPhoto', $scan->id)
        ->assertSee('Scan photo')
        ->assertSeeHtml('data-face-photo')
        ->assertSeeHtml(route('attendance.face-photo', $scan->id))
        ->assertSee('Passed')
        ->call('closePhoto')
        ->assertDontSeeHtml('data-face-photo');
});

it('lists refused QR scans on their own tab', function () {
    StaffFaceLinkAttempt::create([
        'school_id' => $this->school->id, 'user_id' => $this->clerk->id,
        'reason' => 'You do not have permission to take staff attendance.',
        'ip_address' => '49.36.10.21', 'user_agent' => FACE_WEB_TEST_UA, 'created_at' => '2026-09-09 07:40:00',
    ]);

    Livewire::actingAs($this->user)->test(StaffFaceReports::class, ['report' => 'refused'])
        ->assertSee('Kiran Clerk')
        ->assertSee('You do not have permission to take staff attendance.')
        ->assertSee('49.36.10.21')
        ->assertViewHas('count', 1);
});

it('says so when there is nothing to show', function () {
    Livewire::actingAs($this->user)->test(StaffFaceReports::class)
        ->assertSee('No face scan in these dates.');
});

it('opens each tab as a print view with Excel', function (string $report) {
    ($this->scan)('2026-09-09 07:52:00', 'accepted');
    StaffFaceLinkAttempt::create([
        'school_id' => $this->school->id, 'user_id' => $this->clerk->id,
        'reason' => 'This QR has expired. Scan the QR on the office screen again.',
        'created_at' => '2026-09-09 07:40:00',
    ]);

    $test = Livewire::actingAs($this->user)
        ->test(StaffFaceReports::class, ['report' => $report])
        ->call('printReport');

    $url = $test->effects['redirect'] ?? null;
    expect($url)->toContain('/print/');

    $this->actingAs($this->user)->get($url)
        ->assertOk()
        ->assertSee('Test School')
        ->assertSee($report === 'scans' ? 'Meena Rao' : 'Kiran Clerk');

    $excel = $this->actingAs($this->user)->get($url.'?excel=1');
    $excel->assertOk();
    expect((string) $excel->headers->get('content-disposition'))->toContain('.xlsx');
})->with(['scans', 'refused']);

it('keeps the report dates inside the session open in the top bar', function () {
    Livewire::actingAs($this->user)
        ->test(StaffFaceReports::class, ['from' => '2025-01-01', 'to' => '2028-01-01'])
        ->assertSet('from', '2026-04-01')
        ->assertSet('to', '2027-03-31');
});
